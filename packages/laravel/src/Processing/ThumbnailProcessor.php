<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Processing;

use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use UseFlex\MediaCore\Images\EncodedImageVerifier;
use UseFlex\MediaCore\Images\GdImageRenderer;
use UseFlex\MediaCore\Images\ImageGeometry;
use UseFlex\MediaCore\Images\ImagePreset;
use UseFlex\MediaCore\Images\ImagickImageRenderer;
use UseFlex\MediaCore\Storage\StreamObjectStore;
use UseFlex\MediaCore\Storage\VerifiedStreamCopy;
use UseFlex\MediaCore\Video\VideoRenderer;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\ActivityLog;
use UseFlex\MediaStudio\Audio\AudioWaveforms;
use UseFlex\MediaStudio\DocumentThumbnails\DocumentThumbnails;
use UseFlex\MediaStudio\DocumentThumbnails\EncodedThumbnailGenerator;
use UseFlex\MediaStudio\DocumentThumbnails\ThumbnailGenerator;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Renditions\ImagePresets;
use UseFlex\MediaStudio\Renditions\Renditions;
use UseFlex\MediaStudio\Storage\LaravelObjectStore;

final class ThumbnailProcessor
{
    public function supports(object $entry): bool
    {
        return RenditionPlanner::supportsImage($entry);
    }

    public function schedule(object $workspace, object $entry, Principal $principal, ?Model $owner = null, ?string $replace = null, ?string $inlineImagePreset = null): int
    {
        if ($replace !== null && ! in_array($replace, ['keep', 'prune'], true)) {
            throw new \InvalidArgumentException('Invalid rendition retention policy.');
        }
        if (($entry->source_kind ?? 'managed') === 'disk') {
            app(RenditionSource::class)->authorize($workspace, $principal, $entry);
        }
        if ($replace === null && $entry->media_type === 'audio') {
            app(AudioWaveforms::class)->schedule($workspace, $entry, $principal);
        }
        $recipes = app(RenditionPlanner::class)->recipes($workspace, $entry, $principal, $owner);
        if ($recipes === []) {
            return 0;
        }
        $inserted = DB::transaction(function () use ($workspace, $entry, $principal, $replace, $recipes): int {
            $current = DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('id', $entry->id)
                ->where('current_version_id', $entry->current_version_id)->whereNull('trashed_at')->whereNull('purging_at')
                ->lockForUpdate()->first(['id']);
            if ($current === null) {
                return 0;
            }
            $existing = DB::table('fms_renditions')->where('version_id', $entry->current_version_id)
                ->whereIn('preset', array_keys($recipes))->orderBy('id')->lockForUpdate()->get(['id', 'preset', 'state', 'owned'])->keyBy('preset');
            $now = now();
            $principalValues = ['principal_type' => $principal->type, 'principal_id' => $principal->id];
            $new = [];
            $replaced = 0;
            foreach ($recipes as $name => $recipe) {
                ksort($recipe);
                $encoded = json_encode($recipe, JSON_THROW_ON_ERROR);
                $row = $existing->get($name);
                if ($row === null) {
                    $new[] = [
                        'entry_id' => $entry->id, 'version_id' => $entry->current_version_id,
                        'preset' => $name, 'recipe' => $encoded, 'recipe_hash' => hash('sha256', $encoded),
                        ...$principalValues, 'state' => 'queued', 'owned' => true, 'created_at' => $now, 'updated_at' => $now,
                    ];
                } elseif ($replace !== null && $row->owned && in_array($row->state, ['ready', 'failed', 'blocked'], true)) {
                    $replaced += DB::table('fms_renditions')->where('id', $row->id)->update([
                        'replacement_recipe' => $encoded, 'replacement_retention' => $replace, ...$principalValues,
                        'state' => 'queued', 'failure_code' => null, 'attempts' => 0, 'dispatch_attempts' => 0,
                        'last_dispatched_at' => null, 'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => $now,
                    ]);
                }
            }
            if ($new !== []) {
                DB::table('fms_renditions')->insert($new);
                $projection = app(Renditions::class);
                foreach ($new as $row) {
                    $projection->project($entry->id, $entry->current_version_id, $row['preset'], 'queued');
                }
            }

            return count($new) + $replaced;
        }, 3);
        $dispatch = false;
        foreach ($recipes as $recipe) {
            if (RenditionExecution::forRecipe($recipe)->canDispatch()) {
                $dispatch = true;
                break;
            }
        }
        $prewarm = $inlineImagePreset !== null && isset($recipes[$inlineImagePreset]) && $entry->media_type === 'image'
            && RenditionExecution::forRecipe($recipes[$inlineImagePreset])->mode !== 'inline';
        if ($inserted > 0 && ($dispatch || $prewarm)) {
            DB::afterCommit(function () use ($workspace, $entry, $principal, $inlineImagePreset, $dispatch, $prewarm): void {
                $tenant = TenantIdentity::fromWorkspace($workspace);
                if ($prewarm) {
                    try {
                        $this->execute($workspace->public_id, $entry->current_version_id, $principal, $tenant, onlyPreset: $inlineImagePreset);
                    } catch (Throwable $error) {
                        report($error);
                    }
                }
                if ($dispatch) {
                    $this->dispatch($workspace->public_id, $entry->current_version_id, $principal, $tenant);
                }
            });
        }

        return $inserted;
    }

    public function dispatch(string $workspaceId, string $versionId, Principal $principal, ?TenantIdentity $tenant = null): bool
    {
        $dispatchedAt = now();
        $cooldown = $dispatchedAt->copy()->subSeconds(max(30, (int) config('media-studio.processing.native.dispatch_retry_seconds', 600)));
        $work = RenditionWork::eligible(RenditionWork::forPrincipal(
            DB::table('fms_renditions')->where('version_id', $versionId)->where('owned', true),
            $principal,
        ), $dispatchedAt);
        $candidates = (clone $work)->orderBy('id')->get(['id', 'recipe', 'replacement_recipe']);
        $groups = [];
        foreach ($candidates as $row) {
            $route = $this->executionFor($row);
            if ($route->canDispatch()) {
                $groups[$route->key()]['route'] = $route;
                $groups[$route->key()]['ids'][] = $row->id;
            }
        }
        $dispatched = false;
        foreach ($groups as ['route' => $route, 'ids' => $ids]) {
            if ($route->mode === 'inline') {
                try {
                    $this->execute($workspaceId, $versionId, $principal, $tenant, execution: $route);
                    $dispatched = true;
                } catch (Throwable $error) {
                    report($error);
                }

                continue;
            }

            $routed = RenditionExecution::restrict((clone $work)->whereIntegerInRaw('id', $ids), [$route]);
            $dispatched = $this->dispatchQueued($routed, $route, $workspaceId, $versionId, $principal, $tenant,
                $dispatchedAt, $cooldown) || $dispatched;
        }

        return $dispatched;
    }

    private function dispatchQueued(
        Builder $routed,
        RenditionExecution $route,
        string $workspaceId,
        string $versionId,
        Principal $principal,
        ?TenantIdentity $tenant,
        DateTimeInterface $dispatchedAt,
        DateTimeInterface $cooldown,
    ): bool {
        $claimed = $routed->where('dispatch_attempts', '<', RenditionWork::DISPATCH_LIMIT)
            ->where(fn ($q) => $q->whereNull('last_dispatched_at')->orWhere('last_dispatched_at', '<=', $cooldown))
            ->update(['last_dispatched_at' => $dispatchedAt, 'dispatch_attempts' => DB::raw('dispatch_attempts + 1'), 'updated_at' => $dispatchedAt]);
        if ($claimed === 0) {
            return false;
        }
        $job = new GenerateThumbnail($workspaceId, $versionId, $principal->type, $principal->id, $tenant?->type, $tenant?->id, $route->family);
        $job->onQueue($route->queue())->onConnection($route->connection());
        try {
            app(Dispatcher::class)->dispatch($job);

            return true;
        } catch (Throwable $error) {
            DB::transaction(function () use ($workspaceId, $versionId, $dispatchedAt, $principal, $route): void {
                $workspace = DB::table('fms_workspaces')->where('public_id', $workspaceId)->lockForUpdate()->first(['id']);
                if ($workspace === null) {
                    return;
                }
                $queued = RenditionWork::forPrincipal(DB::table('fms_renditions')->where('version_id', $versionId)->where('owned', true)
                    ->where('state', 'queued')->where('last_dispatched_at', $dispatchedAt), $principal);
                RenditionExecution::restrict($queued, [$route]);
                foreach ((clone $queued)->orderBy('id')->lockForUpdate()->get() as $row) {
                    (clone $queued)->where('id', $row->id)
                        ->update(['state' => 'failed', 'failure_code' => 'dispatch_failed', 'updated_at' => now()]);
                    if ($row->object_key === null) {
                        app(Renditions::class)->project($row->entry_id, $versionId, $row->preset, 'failed');
                    }
                }
            }, 3);
            report($error);

            return false;
        }
    }

    public function execute(
        string $workspaceId,
        string $versionId,
        Principal $principal,
        ?TenantIdentity $tenant = null,
        ?string $onlyPreset = null,
        bool $throwPermanentFailures = true,
        ?RenditionExecution $execution = null,
        bool $fromQueue = false,
    ): void {
        $workspace = app(WorkspaceAccess::class)->resolveForWorker($principal, $workspaceId, $tenant, write: true, operation: 'files.process');
        $version = DB::table('fms_asset_versions as v')->join('fms_entries as e', 'e.id', '=', 'v.entry_id')
            ->where('v.id', $versionId)->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')
            ->where('e.current_version_id', $versionId)->select('v.*', 'e.source_kind')->first();
        if ($version === null) {
            return;
        }
        $routes = $execution === null ? RenditionExecution::available() : [$execution];
        $routes = array_values(array_filter($routes, fn (RenditionExecution $route) => $route->enabled()
            && (! $fromQueue || ($route->mode === 'queue' && $route->canDispatch()))));
        $pendingQuery = RenditionExecution::restrict(RenditionWork::eligible(RenditionWork::forPrincipal(
            DB::table('fms_renditions')->where('version_id', $versionId)->where('owned', true),
            $principal,
        ), now()), $routes)
            ->when($onlyPreset !== null, fn ($query) => $query->where('preset', $onlyPreset))
            ->orderBy('id')->limit(16);
        if (count($routes) === 1) {
            $execution = $routes[0];
            $pending = $pendingQuery->pluck('id');
        } else {
            // Legacy jobs may lack a route. Never decode unrelated families as one batch.
            $pendingRows = $pendingQuery->get(['id', 'recipe', 'replacement_recipe']);
            if ($pendingRows->isEmpty()) {
                return;
            }
            $execution = $this->executionFor($pendingRows->first());
            $pending = $pendingRows->filter(fn (object $row) => $this->executionFor($row)->key() === $execution->key())->pluck('id');
        }
        if ($pending->isEmpty()) {
            return;
        }
        $claimedRows = DB::transaction(function () use ($pending, $principal, $workspaceId, $tenant, $versionId, $version, $execution): array {
            $workspace = app(WorkspaceAccess::class)->resolveForWorker($principal, $workspaceId, $tenant, write: true, lock: true, operation: 'files.process');
            $current = DB::table('fms_entries')->where('id', $version->entry_id)->where('workspace_id', $workspace->id)
                ->where('current_version_id', $versionId)->whereNull('trashed_at')->lockForUpdate()->first();
            if ($current === null) {
                return [];
            }
            app(RenditionSource::class)->authorize($workspace, $principal, $current);
            // Workspace writers serialize here. Claim the eligible rows with one
            // update, then read the exact recipes claimed by this worker.
            $token = bin2hex(random_bytes(16));
            $now = now();
            $rows = RenditionWork::eligible(RenditionWork::forPrincipal(
                DB::table('fms_renditions')->whereIntegerInRaw('id', $pending)->where('owned', true),
                $principal,
            ), $now);
            RenditionExecution::restrict($rows, [$execution]);
            $claimed = $rows->update([
                'state' => 'processing', 'lease_token' => $token, 'lease_expires_at' => $now->copy()->addMinutes(5),
                'attempts' => DB::raw('attempts + 1'), 'failure_code' => null, 'updated_at' => $now,
            ]);

            return $claimed === 0 ? [] : DB::table('fms_renditions')
                ->whereIntegerInRaw('id', $pending)->where('lease_token', $token)->orderBy('id')->get()->all();
        }, 3);
        if ($claimedRows === []) {
            return;
        }
        $recipes = $recipeErrors = [];
        foreach ($claimedRows as $row) {
            try {
                $recipes[$row->id] = $this->recipe($row);
            } catch (Throwable $error) {
                $recipeErrors[$row->id] = $error;
            }
        }
        $input = null;
        $image = null;
        $sourceError = null;
        $isVideo = $execution->family === 'video';
        $isDocument = $execution->family === 'document';
        $renderer = null;
        $sourceDimensions = [];
        try {
            if ($isDocument && ! config('media-studio.processing.document_thumbnails.enabled', false)) {
                throw new RuntimeException('document_thumbnails_disabled');
            }
            if ($version->source_kind === 'disk') {
                app(RenditionSource::class)->verify($workspace, $principal, $version);
            }
            $documentLimit = null;
            if ($isDocument) {
                foreach ($recipes as $recipe) {
                    $documentLimit = max($documentLimit ?? 0, min(268435456, (int) ($recipe['max_source_bytes'] ?? 0)));
                }
            }
            $input = $this->readSource($version, $isVideo, $documentLimit);
            $path = stream_get_meta_data($input)['uri'];
            if ($isVideo) {
                $renderer = app(VideoRenderer::class);
            } elseif (! $isDocument) {
                $renderer = match (config('media-studio.processing.native.driver', 'auto')) {
                    'auto' => $this->autoRenderer($version->mime_type, $recipes),
                    'gd' => app(GdImageRenderer::class),
                    'imagick' => app(ImagickImageRenderer::class),
                    default => throw new RuntimeException('encoder_unavailable'),
                };
                $image = $renderer->open($path, (int) config('media-studio.processing.thumbnails.max_pixels', 16000000));
                $sourceDimensions = $image instanceof \GdImage
                    ? ['width' => imagesx($image), 'height' => imagesy($image)]
                    : ['width' => $image->getImageWidth(), 'height' => $image->getImageHeight()];
            }
        } catch (Throwable $error) {
            $sourceError = $error;
        }
        $lastError = null;
        $reuseKeys = [];
        if ($sourceError === null && ! $isVideo && ! $isDocument) {
            $thumbnailPreset = config('media-studio.processing.thumbnails.preset', 'thumbnail-v1');
            $deduplicate = config('media-studio.processing.native.deduplicate', true);
            $sizes = [];
            $thumbnailKey = null;
            foreach ($claimedRows as $row) {
                try {
                    if (! isset($recipes[$row->id])) {
                        continue;
                    }
                    $recipe = $recipes[$row->id];
                    $sizes[$row->id] = [$recipe['quality'], max($recipe['width'], $recipe['height'])];
                    if ($deduplicate && ($recipe['deduplicate'] ?? true)) {
                        $reuseKeys[$row->id] = $this->imageReuseKey($row->preset, $recipe, $sourceDimensions, $workspace, $version);
                        if ($row->preset === $thumbnailPreset) {
                            $thumbnailKey = $reuseKeys[$row->id];
                        }
                    }
                } catch (Throwable) {
                    // Report invalid recipes through the leased row's failure path.
                }
            }
            $priority = static fn (object $row): array => [
                $row->preset === $thumbnailPreset || ($thumbnailKey !== null && ($reuseKeys[$row->id] ?? null) === $thumbnailKey),
                ...($sizes[$row->id] ?? [0, 0]),
            ];
            usort($claimedRows, static fn (object $a, object $b): int => $priority($b) <=> $priority($a));
        }
        $encodedVariants = [];
        $lastRowId = $claimedRows[array_key_last($claimedRows)]->id;
        try {
            foreach ($claimedRows as $row) {
                $token = $row->lease_token;
                $query = fn () => DB::table('fms_renditions')->where('id', $row->id)->where('owned', true);
                $output = null;
                $diskName = $version->disk;
                $disk = null;
                $key = trim($workspace->storage_root, '/').'/'.$workspace->public_id.'/renditions/'.$versionId.'/'.$token.'/'.$row->preset;
                $published = false;
                $stagedId = null;
                try {
                    if (isset($recipeErrors[$row->id])) {
                        throw $recipeErrors[$row->id];
                    }
                    if ($sourceError !== null) {
                        throw $sourceError;
                    }
                    $recipe = $recipes[$row->id];
                    $diskName = $this->destinationDisk($recipe, $workspace, $version);
                    $disk = Storage::disk($diskName);
                    $reuseKey = $reuseKeys[$row->id] ?? null;
                    $shared = $reuseKey === null ? null : ($encodedVariants[$reuseKey] ?? null);
                    $effectiveQuality = $recipe['quality'] ?? 0;
                    if ($shared !== null && $shared['quality'] >= $recipe['quality']) {
                        $effectiveQuality = $shared['quality'];
                        $key = $shared['key'];
                        $dimensions = $shared['dimensions'];
                        $mime = $shared['mime'];
                        $size = $shared['size'];
                        $sha = $shared['sha'];
                    } else {
                        if ($isDocument) {
                            if ((int) $version->size_bytes > $recipe['max_source_bytes']) {
                                throw new RuntimeException('source_too_large');
                            }
                            [$output, $dimensions, $mime] = $this->renderDocument($path, $recipe, $row);
                        } else {
                            $output = tmpfile();
                            if (! is_resource($output)) {
                                throw new RuntimeException('encoding_failed');
                            }
                            if ($renderer instanceof VideoRenderer) {
                                $dimensions = $renderer->render($path, $version->mime_type, $recipe, $output);
                                $mime = $recipe['mime'];
                            } else {
                                $preset = new ImagePreset($row->preset, $recipe);
                                $dimensions = $renderer->render($image, $preset, $output);
                                $mime = $preset->mime();
                                app(EncodedImageVerifier::class)->verify($output, $mime, $dimensions);
                            }
                        }
                        $size = fstat($output)['size'];
                        $sha = hash_file('sha256', stream_get_meta_data($output)['uri']);
                        if ($sha === false || ! rewind($output)) {
                            throw new RuntimeException('encoding_failed');
                        }
                        $stagedId = $this->reserveOutput($workspace, $row, $diskName, $key);
                        if ($stagedId === null) {
                            continue;
                        }
                        (new StreamObjectStore(new LaravelObjectStore($disk)))->write($key, $output);
                    }
                    if ($version->source_kind === 'disk') {
                        $freshWorkspace = app(WorkspaceAccess::class)->resolveForWorker($principal, $workspaceId, $tenant, write: true, operation: 'files.process');
                        app(RenditionSource::class)->verify($freshWorkspace, $principal, $version);
                    }
                    $targetRoot = $workspace->storage_root;
                    $published = DB::transaction(function () use ($principal, $workspaceId, $tenant, $version, $versionId, $row, $query, $token, $key, $mime, $size, $sha, $dimensions, $sourceDimensions, $diskName, $stagedId, $targetRoot, $lastRowId): bool {
                        $workspace = app(WorkspaceAccess::class)->resolveForWorker($principal, $workspaceId, $tenant, write: true, lock: true, operation: 'files.process');
                        if ($workspace->storage_root !== $targetRoot) {
                            throw new RuntimeException('rendition_storage_changed');
                        }
                        $current = DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('id', $version->entry_id)
                            ->where('current_version_id', $versionId)->whereNull('trashed_at')->lockForUpdate()->first();
                        if ($current === null) {
                            $query()->where('lease_token', $token)->update(['state' => 'superseded', 'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);

                            return false;
                        }
                        app(RenditionSource::class)->authorize($workspace, $principal, $current);
                        $values = ['state' => 'ready', 'disk' => $diskName, 'object_key' => $key, 'mime_type' => $mime,
                            'size_bytes' => $size, 'sha256' => $sha, ...$dimensions, 'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => now()];
                        if ($row->replacement_recipe !== null) {
                            $values += [
                                'recipe' => $row->replacement_recipe, 'recipe_hash' => hash('sha256', $row->replacement_recipe),
                                'replacement_recipe' => null, 'replacement_retention' => null,
                            ];
                        }
                        if ($query()->where('lease_token', $token)->where('lease_expires_at', '>', now())->where('state', 'processing')->update($values) !== 1) {
                            return false;
                        }
                        if ($stagedId !== null) {
                            DB::table('fms_retired_renditions')->where('id', $stagedId)->delete();
                        }
                        if ($row->replacement_recipe !== null && $row->object_key !== null) {
                            DB::table('fms_retired_renditions')->insert([
                                'workspace_id' => $workspace->id, 'disk' => $row->disk, 'object_key' => $row->object_key,
                                'retired_at' => now(),
                                'delete_after' => $row->replacement_retention === 'prune'
                                    ? now()->addSeconds(max(3600, (int) config('media-studio.processing.native.retirement_grace_seconds', 86400))) : null,
                            ]);
                        }
                        app(Renditions::class)->project($current->id, $versionId, $row->preset, 'ready',
                            (object) ['preset' => $row->preset, ...$values], entry: $current);
                        if ($sourceDimensions !== [] && ($sourceDimensions['width'] !== (int) $current->width
                            || $sourceDimensions['height'] !== (int) $current->height)) {
                            DB::table('fms_entries')->where('id', $current->id)->update($sourceDimensions);
                        }
                        if ($row->id === $lastRowId && ! DB::table('fms_renditions')->where('version_id', $versionId)
                            ->where('owned', true)->whereIn('state', ['queued', 'processing', 'failed'])->exists()) {
                            app(OriginalRetention::class)->promote($workspace, $current, $version);
                            app(ActivityLog::class)->record($workspace, $principal, $current, 'processed', $versionId);
                        }

                        return true;
                    }, 3);
                    if ($published && $reuseKey !== null) {
                        $encodedVariants[$reuseKey] = ['key' => $key, 'dimensions' => $dimensions, 'mime' => $mime,
                            'size' => $size, 'sha' => $sha, 'quality' => $effectiveQuality];
                    }
                } catch (Throwable $error) {
                    $known = [
                        'encoder_unavailable', 'source_too_large', 'source_unavailable', 'source_changed',
                        'unsupported_dimensions', 'unsupported_image', 'rotation_failed', 'encoding_failed',
                        'encoded_image_invalid', 'image_memory_limit', 'output_too_large', 'metadata_requires_imagick', 'rendition_storage_changed',
                        'document_thumbnails_disabled', 'document_renderer_unavailable', 'document_font_unavailable',
                        'document_isolation_required', 'document_render_failed', 'document_vips_render_failed',
                        'document_output_too_large', 'document_render_timeout', 'document_archive_invalid', 'document_archive_too_large',
                        'document_active_content', 'document_external_content', 'document_format_unsupported',
                        'document_temp_failed', 'document_zip_unavailable', 'process_output_limit',
                    ];
                    $failure = in_array($error->getMessage(), $known, true) ? $error->getMessage() : 'processing_failed';
                    DB::transaction(function () use ($workspace, $query, $token, $row, $versionId, $failure): void {
                        $locked = DB::table('fms_workspaces')->where('id', $workspace->id)->lockForUpdate()->first(['id']);
                        if ($locked === null) {
                            return;
                        }
                        $failed = $query()->where('state', 'processing')->where('lease_token', $token)
                            ->update(['state' => 'failed', 'lease_token' => null, 'lease_expires_at' => null,
                                'failure_code' => $failure, 'updated_at' => now()]);
                        if ($failed === 1 && $row->object_key === null) {
                            app(Renditions::class)->project($row->entry_id, $versionId, $row->preset, 'failed');
                        }
                    }, 3);
                    if ($throwPermanentFailures || ! RenditionWork::isPermanent($failure)) {
                        $lastError = $error;
                    }
                } finally {
                    if (is_resource($output)) {
                        fclose($output);
                    }
                    if ($stagedId !== null && ! $published) {
                        try {
                            if (! DB::table('fms_renditions')->where('disk', $diskName)->where('object_key', $key)->exists()
                                && ! DB::table('fms_asset_versions')->where('disk', $diskName)->where('object_key', $key)->exists()
                                && ($disk->delete($key) || ! $disk->exists($key))) {
                                DB::table('fms_retired_renditions')->where('id', $stagedId)->delete();
                            }
                        } catch (Throwable $cleanupError) {
                            report($cleanupError);
                        }
                    }
                }
            }
        } finally {
            if ($image instanceof \Imagick) {
                $image->clear();
            }
            $image = null;
            if (is_resource($input)) {
                fclose($input);
            }
        }
        if ($lastError !== null) {
            throw $lastError;
        }
    }

    /** @return array{resource, array, string} */
    private function renderDocument(string $path, array $recipe, object $row): array
    {
        $generator = app($recipe['document_generator']);
        if (! $generator instanceof ThumbnailGenerator) {
            throw new RuntimeException('document_renderer_unavailable');
        }

        $preset = new ImagePreset($row->preset, DocumentThumbnails::imageRecipe($recipe));
        $mime = $preset->mime();
        $raster = null;
        $output = null;
        $image = null;
        try {
            if ($generator instanceof EncodedThumbnailGenerator) {
                $output = $generator->rasterize($path, $recipe);
                $this->checkDocumentRaster($output, $recipe['max_raster_bytes']);
                $dimensions = app(EncodedImageVerifier::class)->dimensions($output, $mime);
                if ($dimensions['width'] > $recipe['width'] || $dimensions['height'] > $recipe['height']) {
                    throw new RuntimeException('encoded_image_invalid');
                }
            } else {
                $raster = $generator->rasterize($path, $recipe);
                $this->checkDocumentRaster($raster, $recipe['max_raster_bytes']);
                $renderer = $this->autoRenderer('image/png', [$recipe]);
                $image = $renderer->open(stream_get_meta_data($raster)['uri'], 16777216);
                $output = tmpfile();
                if (! is_resource($output)) {
                    throw new RuntimeException('encoding_failed');
                }
                $dimensions = $renderer->render($image, $preset, $output);
                $this->checkDocumentRaster($output, $recipe['max_raster_bytes']);
                app(EncodedImageVerifier::class)->verify($output, $mime, $dimensions);
            }

            return [$output, $dimensions, $mime];
        } catch (Throwable $error) {
            if (is_resource($output)) {
                fclose($output);
            }
            throw $error;
        } finally {
            if ($image instanceof \Imagick) {
                $image->clear();
            }
            if (is_resource($raster)) {
                fclose($raster);
            }
        }
    }

    private function checkDocumentRaster(mixed $stream, int $maximum): void
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('document_render_failed');
        }
        $bytes = fstat($stream)['size'] ?? 0;
        if ($bytes < 1 || $bytes > $maximum) {
            throw new RuntimeException('document_output_too_large');
        }
    }

    private function reserveOutput(object $workspace, object $row, string $disk, string $key): ?int
    {
        return DB::transaction(function () use ($workspace, $row, $disk, $key): ?int {
            $locked = DB::table('fms_workspaces')->where('id', $workspace->id)->whereNull('tree_operation_id')
                ->whereNull('encryption_operation')->whereNull('retirement_id')->lockForUpdate()->first(['id', 'storage_root']);
            if ($locked === null || $locked->storage_root !== $workspace->storage_root) {
                return null;
            }
            $now = now();
            $lease = DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
                ->where('r.id', $row->id)->where('r.state', 'processing')->where('r.lease_token', $row->lease_token)
                ->where('r.lease_expires_at', '>', $now)->whereColumn('r.version_id', 'e.current_version_id')
                ->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')->whereNull('e.purging_at')->first(['r.id']);
            if ($lease === null) {
                return null;
            }

            // Publication removes this receipt. After a crash the normal rendition
            // pruner can reclaim the exact native object key without listing storage.
            return DB::table('fms_retired_renditions')->insertGetId([
                'workspace_id' => $workspace->id, 'disk' => $disk, 'object_key' => $key,
                'retired_at' => $now, 'delete_after' => $now->copy()->addDay(),
            ]);
        }, 3);
    }

    private function executionFor(object $row): RenditionExecution
    {
        $recipe = json_decode($row->replacement_recipe ?? $row->recipe ?? '{}', true, 16, JSON_THROW_ON_ERROR);

        return RenditionExecution::forRecipe($recipe);
    }

    private function recipe(object $row): array
    {
        $encoded = $row->replacement_recipe ?? $row->recipe;

        return $encoded === null ? ImagePresets::configured()[$row->preset]->recipe : json_decode($encoded, true, 16, JSON_THROW_ON_ERROR);
    }

    private function destinationDisk(array $recipe, object $workspace, object $version): string
    {
        return $recipe['disk'] ?? ($version->source_kind === 'disk' ? $workspace->disk : $version->disk);
    }

    private function imageReuseKey(string $name, array $recipe, array $dimensions, object $workspace, object $version): string
    {
        $geometry = ImageGeometry::forPreset($dimensions['width'], $dimensions['height'], new ImagePreset($name, $recipe));
        $disk = $this->destinationDisk($recipe, $workspace, $version);
        unset($recipe['width'], $recipe['height'], $recipe['quality'], $recipe['deduplicate']);
        ksort($recipe);

        return hash('sha256', json_encode([$geometry, $recipe, $disk], JSON_THROW_ON_ERROR));
    }

    private function autoRenderer(string $mimeType, array $recipes): GdImageRenderer|ImagickImageRenderer
    {
        if (! extension_loaded('gd')) {
            return app(ImagickImageRenderer::class);
        }

        $inputFormat = substr($mimeType, strlen('image/'));
        if (! extension_loaded('imagick')) {
            return app(GdImageRenderer::class);
        }
        if (! GdImageRenderer::supports($inputFormat) && \Imagick::queryFormats(strtoupper($inputFormat)) !== []) {
            return app(ImagickImageRenderer::class);
        }

        $formats = [$inputFormat];
        $preserveMetadata = false;
        foreach ($recipes as $recipe) {
            $formats[] = $recipe['format'] ?? 'webp';
            $preserveMetadata = $preserveMetadata || ($recipe['strip_metadata'] ?? true) === false;
        }
        $formats = array_unique($formats);
        $missingFromGd = array_filter($formats, fn (string $format): bool => ! GdImageRenderer::supports($format));
        if (($preserveMetadata || $missingFromGd !== []) && array_reduce($formats, fn (bool $available, string $format): bool => $available && \Imagick::queryFormats(strtoupper($format)) !== [], true)) {
            return app(ImagickImageRenderer::class);
        }

        return app(GdImageRenderer::class);
    }

    private function readSource(object $version, bool $video, ?int $documentLimit = null): mixed
    {
        $maxBytes = $video
            ? RenditionPlanner::videoSourceLimit()
            : (int) config('media-studio.processing.thumbnails.max_source_bytes', 26214400);
        $maxBytes = $documentLimit ?? $maxBytes;
        $expected = (int) $version->size_bytes;
        if ($expected > $maxBytes) {
            throw new RuntimeException('source_too_large');
        }
        $input = tmpfile();
        $source = null;
        try {
            $source = Storage::disk($version->disk)->readStream($version->object_key);
            if (! is_resource($input) || ! is_resource($source)) {
                throw new RuntimeException('source_unavailable');
            }
            VerifiedStreamCopy::copy($source, $input, $expected, $version->sha256);

            return $input;
        } catch (Throwable $error) {
            if (is_resource($input)) {
                fclose($input);
            }
            throw $error;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }
}
