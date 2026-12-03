<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Workspaces;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Assistant\AssistantAttachments;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Library\AssetRights;
use UseFlex\MediaStudio\Navigation\NavigationChanges;
use UseFlex\MediaStudio\Sharing\ArchiveStorage;
use UseFlex\MediaStudio\Uploads\UploadAttempts;
use UseFlex\MediaStudio\Uploads\UploadSessions;

final class WorkspaceRetirement
{
    private ?array $entryTables = null;

    public function __construct(private WorkspaceAccess $access) {}

    public function start(Authenticatable $actor, string $source, string $confirmation, string $mode, ?string $target): array
    {
        abort_unless(config('media-studio.workspaces.enabled', true), 403);
        $principal = Principal::fromUser($actor);
        $id = DB::transaction(function () use ($principal, $source, $confirmation, $mode, $target) {
            $w = $this->access->resolve($principal, $source, lock: true);
            abort_unless($w->role === 'owner', 403);
            abort_unless(hash_equals($w->name, $confirmation), 422, 'Confirm the exact workspace name.');
            if ($w->retirement_id !== null) {
                $saved = DB::table('fms_workspace_operations')->where('id', $w->retirement_id)->first(['mode', 'target']);
                abort_unless($saved !== null && $saved->mode === $mode && $saved->target === ($mode === 'move' ? $target : null), 409, 'Another workspace removal request is already in progress.');

                return $w->retirement_id;
            }
            $w = $this->access->resolve($principal, $source, write: true, lock: true);
            abort_if(DB::table('fms_workspace_defaults')->where('workspace_id', $w->id)->exists(), 409, 'Select another default workspace first.');
            abort_unless(in_array($mode, ['move', 'delete'], true), 422);
            abort_if(AssetRights::workspaceHasHolds((int) $w->id), 409, 'A file in this workspace is on legal hold.');
            if ($mode === 'move') {
                $t = $this->access->resolve($principal, (string) $target, true, true);
                abort_unless($t->role === 'owner' && $t->id !== $w->id && ! $t->retirement_id, 422, 'Choose another owned active workspace.');
            }
            if ($mode === 'delete') {
                abort_if(DB::table('fms_usages')->where('workspace_id', $w->id)->exists(), 409, 'Remove application references before deleting the workspace.');
            }
            abort_if(DB::table('fms_entries')->where('workspace_id', $w->id)->whereNotNull('purging_at')->exists(), 409, 'Wait for pending trash cleanup before removing the workspace.');
            abort_if(DB::table('fms_upload_attempts')->where('workspace_public_id', $w->public_id)->whereNull('writer_finished_at')->where('lease_expires_at', '>', now())->exists(), 409, 'Wait for active upload writes to finish.');
            abort_if(DB::table('fms_renditions')->whereIn('entry_id', DB::table('fms_entries')->select('id')->where('workspace_id', $w->id))->where('state', 'processing')->where('lease_expires_at', '>', now())->exists(), 409, 'Wait for active file processing to finish.');
            abort_if(DB::table('fms_upload_sessions')->where('workspace_id', $w->id)->where('state', 'finalizing')->where('lease_expires_at', '>', now())->exists(), 409, 'Wait for active uploads to finish.');
            if (Schema::hasTable('fms_ai_runs')) {
                abort_if(DB::table('fms_ai_runs')->whereIn('conversation_id', DB::table('fms_ai_conversations')->select('id')->where('workspace_id', $w->id))->whereIn('state', ['queued', 'running'])->exists(), 409, 'Stop active assistant responses first.');
            }
            abort_if(DB::table('fms_archive_jobs')->where('workspace_id', $w->id)->whereIn('state', ['queued', 'processing'])->exists(), 409, 'Wait for active archives to finish.');
            $id = (string) Str::ulid();
            $tenant = TenantIdentity::fromWorkspace($w);
            DB::table('fms_workspace_operations')->insert(['id' => $id, 'workspace' => $source, 'source_id' => $w->id, 'name' => $w->name, 'mode' => $mode, 'target' => $mode === 'move' ? $target : null, 'principal_type' => $principal->type, 'principal_id' => $principal->id, 'principal_key' => $principal->key(), 'tenant_type' => $tenant?->type, 'tenant_id' => $tenant?->id, 'state' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('fms_workspaces')->where('id', $w->id)->update(['retirement_id' => $id]);
            DB::table('fms_shares')->where('workspace_id', $w->id)->update(['revoked_at' => now(), 'revision' => DB::raw('revision + 1')]);
            DB::table('fms_upload_sessions')->where('workspace_id', $w->id)->whereIn('state', ['uploading', 'initializing'])->update(['state' => 'cancelled', 'expires_at' => now()]);

            return $id;
        }, 3);

        return $this->card(DB::table('fms_workspace_operations')->where('id', $id)->first());
    }

    public function dispatch(string $id): void
    {
        $now = now();
        if (DB::table('fms_workspace_operations')->where('id', $id)->whereIn('state', ['queued', 'working'])
            ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
            ->where(fn ($query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', $now->copy()->subMinutes(5)))
            ->update(['dispatched_at' => $now]) !== 1) {
            return;
        }

        $job = new RetireWorkspaceJob($id);
        $job->onConnection(config('media-studio.workspaces.operations.connection'))->onQueue(config('media-studio.workspaces.operations.queue', 'media'));
        try {
            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $error) {
            // An acknowledged dispatch may already have reached the queue. The worker's lease deduplicates it.
            report($error);
        }
    }

    public function card(object $o): array
    {
        return ['id' => $o->id, 'workspace' => $o->workspace, 'mode' => $o->mode, 'target' => $o->target, 'state' => $o->state, 'phase' => $o->phase, 'processed' => (int) $o->processed, 'error' => $o->error];
    }

    private function authorize(object $o): array
    {
        abort_unless(DB::table('fms_workspace_operations')->where('id', $o->id)->where('lease', $o->lease)->where('lease_until', '>', now())->exists(), 409, 'Workspace operation lease expired.');
        $p = new Principal($o->principal_type, $o->principal_id);
        $tenant = $o->tenant_type ? new TenantIdentity($o->tenant_type, $o->tenant_id) : null;
        // The source is intentionally frozen. Recheck the owner without bypassing tenant/permission policy.
        $w = $this->access->resolveForWorker($p, $o->workspace, $tenant, false, true, 'workspaces.manage');
        abort_unless($w->role === 'owner' && $w->retirement_id === $o->id, 403);
        $target = $o->target ? $this->access->resolveForWorker($p, $o->target, $tenant, true, true, 'workspaces.manage') : null;
        if ($target) {
            abort_unless($target->role === 'owner', 403);
        }

        return [$w, $target];
    }

    public function step(string $id): void
    {
        $token = bin2hex(random_bytes(16));
        $o = DB::transaction(function () use ($id, $token) {
            $o = DB::table('fms_workspace_operations')->where('id', $id)->lockForUpdate()->first();
            if (! $o || in_array($o->state, ['completed', 'failed'], true) || $o->lease_until && $o->lease_until > now()->toDateTimeString()) {
                return null;
            }
            DB::table('fms_workspace_operations')->where('id', $id)->update(['state' => 'working', 'dispatched_at' => null, 'lease' => $token, 'lease_until' => now()->addMinutes(5), 'updated_at' => now()]);
            $o->lease = $token;

            return $o;
        });
        if (! $o) {
            return;
        }
        try {
            [$w, $target] = DB::transaction(fn () => $this->authorize($o));
            if ($o->phase === 'entries') {
                if ($target && ! $o->folder_id) {
                    $o->folder_id = DB::transaction(function () use ($o, $target) {
                        $this->authorize($o);
                        $name = mb_substr($o->name, 0, 140).' ('.substr($o->id, -8).')';
                        $folder = DB::table('fms_entries')->insertGetId(['workspace_id' => $target->id, 'public_id' => (string) Str::ulid(), 'parent_id' => null, 'parent_scope' => 0, 'kind' => 'folder', 'sort_group' => 0, 'name' => $name, 'normalized_name' => mb_strtolower($name), 'created_at' => now(), 'updated_at' => now()]);
                        app(NavigationChanges::class)->record((int) $target->id, 'workspace-transfer', []);
                        DB::table('fms_workspace_operations')->where('id', $o->id)->update(['folder_id' => $folder]);

                        return $folder;
                    });
                }
                $entries = DB::table('fms_entries as e')->where('e.workspace_id', $w->id);
                if ($target) {
                    $entries->where(fn ($query) => $query->whereNull('e.parent_id')
                        ->orWhereExists(DB::table('fms_entries as p')->selectRaw('1')->whereColumn('p.id', 'e.parent_id')
                            ->where('p.workspace_id', $target->id)))->orderBy('e.id');
                } else {
                    $entries->whereNotExists(DB::table('fms_entries as c')->selectRaw('1')->whereColumn('c.parent_id', 'e.id'))->orderByDesc('e.id');
                }
                $remaining = 5;
                while ($remaining > 0) {
                    $ready = (clone $entries)->limit($remaining)->get();
                    if ($ready->isEmpty()) {
                        abort_if(DB::table('fms_entries')->where('workspace_id', $w->id)->exists(), 409, 'The folder hierarchy cannot be traversed.');
                        $this->phase($o, 'extras');
                        break;
                    }
                    foreach ($ready as $entry) {
                        $this->entry($o, $w, $target, $entry);
                    }
                    $remaining -= $ready->count();
                }
            } elseif ($o->phase === 'extras') {
                $session = DB::table('fms_upload_sessions')->where('workspace_id', $w->id)->whereNull('cleaned_at')->orderBy('id')->first();
                if ($session) {
                    abort_unless(app(UploadSessions::class)->cleanup($session), 409, 'Upload cleanup is not complete.');
                } elseif (Schema::hasTable('fms_ai_attachments') && ($attachment = DB::table('fms_ai_attachments')->where('workspace_id', $w->id)->first())) {
                    $path = app(AssistantAttachments::class)->path($attachment->id);
                    if (is_file($path) && ! unlink($path)) {
                        throw new RuntimeException('Attachment cleanup failed.');
                    }
                    DB::table('fms_ai_attachments')->where('id', $attachment->id)->delete();
                } elseif ($archive = DB::table('fms_archive_jobs')->where('workspace_id', $w->id)->first()) {
                    if ($archive->object_key) {
                        abort_unless(ArchiveStorage::ownsKey($archive->id, $archive->object_key), 409, 'Archive storage ownership could not be verified.');
                        DB::table('fms_workspace_objects')->insertOrIgnore($this->objectPlan($o, null, 'archive', $archive->id, $archive->disk, $archive->object_key, null, null));
                    }
                    DB::table('fms_archive_jobs')->where('id', $archive->id)->delete();
                } elseif (DB::table('fms_retired_renditions')->where('workspace_id', $w->id)->exists()) {
                    foreach (DB::table('fms_retired_renditions')->where('workspace_id', $w->id)->orderBy('id')->limit(20)->get() as $retired) {
                        abort_unless(str_starts_with($retired->object_key, trim($w->storage_root, '/').'/'.$w->public_id.'/renditions/'), 409, 'Retired object ownership could not be verified.');
                        DB::table('fms_workspace_objects')->insertOrIgnore($this->objectPlan($o, null, 'retired', (string) $retired->id, $retired->disk, $retired->object_key, null, null));
                        DB::table('fms_retired_renditions')->where('id', $retired->id)->delete();
                    }
                } elseif (DB::table('fms_upload_attempts')->where('workspace_public_id', $w->public_id)->whereNotNull('writer_finished_at')->exists()) {
                    $attempts = DB::table('fms_upload_attempts')->where('workspace_public_id', $w->public_id)->whereNotNull('writer_finished_at')->orderBy('id')->limit(100)->get();
                    foreach ($attempts as $attempt) {
                        if (! in_array($attempt->state, ['accepted', 'retained'], true) && ! $attempt->cleaned_at) {
                            DB::table('fms_upload_attempts')->where('id', $attempt->id)->update(['next_cleanup_at' => now()]);
                            app(UploadAttempts::class)->cleanup($attempt->id);
                            abort_unless(DB::table('fms_upload_attempts')->where('id', $attempt->id)->whereNotNull('cleaned_at')->exists(), 409, 'Upload cleanup is not complete.');
                        }
                    }
                    DB::table('fms_upload_attempts')->whereIn('id', $attempts->pluck('id'))->delete();
                } else {
                    $this->phase($o, 'objects');
                }
            } elseif ($o->phase === 'objects') {
                $objects = DB::table('fms_workspace_objects')->where('operation', $id)->whereNull('deleted_at')->orderBy('id')->limit(20)->get();
                foreach ($objects as $object) {
                    DB::transaction(fn () => $this->authorize($o));
                    $referenced = DB::table('fms_entries')->where(fn ($q) => $q->where(fn ($q) => $q->where('thumbnail_disk', $object->disk)->where('thumbnail_key', $object->object_key))->orWhere(fn ($q) => $q->where('preview_disk', $object->disk)->where('preview_key', $object->object_key)))->exists() || DB::table('fms_asset_versions')->where('disk', $object->disk)->where('object_key', $object->object_key)->exists() || DB::table('fms_renditions')->where('disk', $object->disk)->where('object_key', $object->object_key)->exists();
                    if (! $referenced) {
                        $disk = Storage::disk($object->disk);
                        if (! $disk->delete($object->object_key) && $disk->exists($object->object_key)) {
                            throw new RuntimeException('Storage cleanup failed.');
                        }
                    }
                    DB::table('fms_workspace_objects')->where('id', $object->id)->update(['deleted_at' => now()]);
                }
                if ($objects->isEmpty()) {
                    $this->phase($o, 'finalize');
                }
            } elseif ($o->phase === 'finalize') {
                DB::transaction(function () use ($o) {
                    [$w] = $this->authorize($o);
                    abort_if(DB::table('fms_entries')->where('workspace_id', $w->id)->exists(), 409);
                    abort_if(DB::table('fms_usages')->where('workspace_id', $w->id)->exists(), 409, 'The workspace still has application references.');
                    DB::table('fms_workspaces')->where('id', $w->id)->delete();
                    DB::table('fms_workspace_operations')->where('id', $o->id)->update(['state' => 'completed', 'error' => null]);
                });
            }
            DB::table('fms_workspace_operations')->where('id', $id)->where('lease', $token)->update(['lease' => null, 'lease_until' => null, 'updated_at' => now()]);
            $connection = config('media-studio.workspaces.operations.connection') ?? config('queue.default');
            if (config('queue.connections.'.$connection.'.driver') !== 'sync') {
                $this->dispatch($id);
            }
        } catch (Throwable $e) {
            DB::table('fms_workspace_operations')->where('id', $id)->where('lease', $token)->update(['state' => 'failed', 'error' => 'Operation stopped. Review permissions, active jobs or storage, then retry.', 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
            report($e);
        }
    }

    private function phase(object $o, string $phase): void
    {
        DB::table('fms_workspace_operations')->where('id', $o->id)->update(['phase' => $phase]);
    }

    private function objectPlan(object $o, ?int $entry, string $table, string $row, string $disk, string $key, ?string $targetDisk, ?string $targetKey): array
    {
        return [
            'operation' => $o->id, 'entry_id' => $entry, 'source_table' => $table, 'source_id' => $row,
            'disk' => $disk, 'object_key' => $key, 'target_disk' => $targetDisk, 'target_key' => $targetKey,
            'identity' => hash('sha256', json_encode([$o->id, $table, $row, $disk, $key], JSON_THROW_ON_ERROR)),
        ];
    }

    private function entry(object $o, object $w, ?object $target, object $e): void
    {
        $prefix = trim($w->storage_root, '/').'/'.$w->public_id.'/';
        $targetPrefix = $target ? trim($target->storage_root, '/').'/'.$target->public_id.'/' : null;
        $plans = [];
        $originals = [];
        foreach (['fms_asset_versions', 'fms_renditions'] as $table) {
            $rows = DB::table($table)->where('entry_id', $e->id)->limit(1001)->get();
            abort_if($rows->count() > 1000, 409, 'Per-entry object budget exceeded.');
            foreach ($rows as $r) {
                if (! $r->object_key || $table === 'fms_renditions' && ! $r->owned) {
                    continue;
                }
                if ($table === 'fms_asset_versions' && $e->source_kind !== 'managed') {
                    continue;
                }
                abort_unless(str_starts_with($r->object_key, $prefix) && ! str_contains($r->object_key, '..'), 409, 'Object namespace ownership could not be verified.');
                $plan = $this->objectPlan($o, $e->id, $table, (string) $r->id, $r->disk, $r->object_key, $target?->disk, $target ? $targetPrefix.substr($r->object_key, strlen($prefix)) : null);
                $plans[$plan['identity']] = $plan;
                if ($table === 'fms_asset_versions') {
                    $originals[$r->id] = $r;
                }
            }
        }
        foreach (array_chunk($plans, 90) as $batch) {
            DB::table('fms_workspace_objects')->insertOrIgnore($batch);
        }
        $objects = $target ? DB::table('fms_workspace_objects')->where('operation', $o->id)->where('entry_id', $e->id)->get() : [];
        foreach ($objects as $object) {
            $plan = $plans[$object->identity] ?? null;
            abort_unless($plan !== null && $plan['target_disk'] === $object->target_disk && $plan['target_key'] === $object->target_key, 409, 'The transfer storage configuration changed. Restore it before retrying.');
            if ($object->copied_at !== null) {
                continue;
            }

            DB::transaction(fn () => $this->authorize($o));
            $this->copyObject($object, $object->source_table === 'fms_asset_versions' ? $originals[$object->source_id] : null);
            DB::table('fms_workspace_objects')->where('id', $object->id)->update(['copied_at' => now()]);
        }
        DB::transaction(function () use ($o, $e, $target, $objects) {
            $this->authorize($o);
            $row = DB::table('fms_entries')->where('id', $e->id)->lockForUpdate()->first();
            abort_unless($row && (int) $row->workspace_id === (int) $o->source_id && (int) $row->revision === (int) $e->revision, 409);
            if ($target) {
                $values = ['workspace_id' => $target->id, 'parent_id' => $row->parent_id ?? $o->folder_id, 'parent_scope' => $row->parent_id ?? $o->folder_id, 'revision' => $row->revision + 1, 'updated_at' => now()];
                foreach ($objects as $object) {
                    DB::table($object->source_table)->where('id', $object->source_id)->update(['disk' => $object->target_disk, 'object_key' => $object->target_key]);
                    foreach (['thumbnail', 'preview'] as $variant) {
                        if ($row->{$variant.'_key'} === $object->object_key && $row->{$variant.'_disk'} === $object->disk) {
                            $values[$variant.'_key'] = $object->target_key;
                            $values[$variant.'_disk'] = $object->target_disk;
                        }
                    }
                }
                $this->moveTags((int) $e->id, (int) $target->id);
                foreach ($this->entryTables ??= array_values(array_filter(['fms_usages', 'fms_comments', 'fms_personal_entries', 'fms_spatie_sources', 'fms_disk_sources', 'fms_search_content', 'fms_content_jobs', 'fms_ai_labels'], fn ($table) => Schema::hasTable($table) && Schema::hasColumn($table, 'entry_id') && Schema::hasColumn($table, 'workspace_id'))) as $table) {
                    DB::table($table)->where('entry_id', $e->id)->update(['workspace_id' => $target->id]);
                }
                DB::table('fms_entries')->where('id', $e->id)->update($values);
                app(NavigationChanges::class)->record((int) $target->id, 'workspace-transfer', []);
            } else {
                abort_if(DB::table('fms_usages')->where('entry_id', $e->id)->exists(), 409, 'Remove application references before deleting the file.');
                DB::table('fms_entries')->where('id', $e->id)->delete();
            }
            app(NavigationChanges::class)->record((int) $o->source_id, 'workspace-transfer', []);
            DB::table('fms_workspace_operations')->where('id', $o->id)->increment('processed');
        }, 3);
    }

    private function moveTags(int $entryId, int $workspaceId): void
    {
        $source = DB::table('fms_entry_tags as et')->join('fms_tags as t', 't.id', '=', 'et.tag_id')
            ->where('et.entry_id', $entryId);
        $tags = (clone $source)->orderBy('et.tag_id')->limit(1001)->get(['t.locale', 't.name', 't.normalized_name']);
        if ($tags->isEmpty()) {
            return;
        }
        abort_if($tags->count() > 1000, 409, 'Per-entry tag budget exceeded.');

        foreach ($tags->chunk(180) as $batch) {
            DB::table('fms_tags')->insertOrIgnore($batch->map(static fn (object $tag): array => [
                'workspace_id' => $workspaceId, 'public_id' => (string) Str::ulid(),
                'locale' => $tag->locale, 'name' => $tag->name, 'normalized_name' => $tag->normalized_name,
            ])->all());
        }
        $targetIds = $source->join('fms_tags as target', function ($join) use ($workspaceId): void {
            $join->on('target.locale', '=', 't.locale')->on('target.normalized_name', '=', 't.normalized_name')
                ->where('target.workspace_id', '=', $workspaceId);
        })->pluck('target.id')->all();
        abort_unless(count($targetIds) === $tags->count(), 409, 'Some tags could not be moved.');

        DB::table('fms_entry_tags')->where('entry_id', $entryId)->delete();
        foreach (array_chunk(array_unique($targetIds), 400) as $batch) {
            DB::table('fms_entry_tags')->insert(array_map(static fn ($id): array => ['entry_id' => $entryId, 'tag_id' => $id], $batch));
        }
    }

    private function copyObject(object $object, ?object $original): void
    {
        $source = Storage::disk($object->disk);
        $target = Storage::disk($object->target_disk);
        $expectedHash = $original === null ? $this->digest($source->readStream($object->object_key)) : $original->sha256;
        abort_unless(is_string($expectedHash) && preg_match('/\A[a-f0-9]{64}\z/', $expectedHash), 409, 'The source object has no valid checksum.');

        $stream = $source->readStream($object->object_key);
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot read the source object.');
        }
        try {
            if (! $target->put($object->target_key, $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('Cannot copy the source object.');
            }
        } finally {
            fclose($stream);
        }

        $actualHash = $this->digest($target->readStream($object->target_key), $original === null ? null : (int) $original->size_bytes);
        abort_unless(hash_equals($expectedHash, $actualHash), 409, 'The copied object does not match the source checksum.');
    }

    private function digest(mixed $stream, ?int $expectedSize = null): string
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot read the object for verification.');
        }
        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            if (! feof($stream) || ($expectedSize !== null && $bytes !== $expectedSize)) {
                throw new RuntimeException('Cannot verify all object bytes.');
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
