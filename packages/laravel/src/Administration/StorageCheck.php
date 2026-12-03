<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class StorageCheck
{
    public function enqueue(string $workspaceId): void
    {
        DB::transaction(static function () use ($workspaceId): void {
            $workspace = DB::table('fms_workspaces')->where('public_id', $workspaceId)->lockForUpdate()->first(['id']);
            abort_unless($workspace, 404);
            $previous = DB::table('fms_admin_storage_checks')->where('workspace_id', $workspace->id)->lockForUpdate()->first();
            if ($previous && json_decode($previous->progress, true, flags: JSON_THROW_ON_ERROR)['phase'] !== 'complete') {
                return;
            }
            // Queued rows are initialized in the scheduler. No filesystem request runs in HTTP.
            $progress = ['phase' => 'queued', 'checked' => 0, 'missing' => 0, 'unableToVerify' => 0,
                'orphanCandidates' => null, 'listedBytes' => null];
            DB::table('fms_admin_storage_checks')->upsert([[
                'workspace_id' => $workspace->id, 'scope_hash' => str_repeat('0', 64),
                'progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'updated_at' => now()->utc(),
            ]], ['workspace_id'], ['scope_hash', 'progress', 'updated_at']);
        }, 3);
    }

    public function scheduled(): void
    {
        $workspaces = array_values(array_filter(array_slice((array) config('media-studio.administration.storage_checks', []), 0, 60),
            static fn ($value): bool => is_string($value) && Str::isUlid($value)));
        $active = DB::table('fms_admin_storage_checks as c')->join('fms_workspaces as w', 'w.id', '=', 'c.workspace_id')
            ->where('c.progress->phase', '!=', 'complete')->orderBy('c.updated_at')->orderBy('c.workspace_id')->value('w.public_id');
        $minute = intdiv(now()->getTimestamp(), 60);
        $next = $workspaces !== [] && ($active === null || $minute % 2 === 0)
            ? $workspaces[intdiv($minute, 2) % count($workspaces)] : $active;
        if ($next !== null) {
            try {
                $this->advance($next);
            } catch (\Throwable $failure) {
                $query = DB::table('fms_admin_storage_checks')->whereIn('workspace_id', DB::table('fms_workspaces')->where('public_id', $next)->select('id'));
                $progress = $query->value('progress');
                if ($progress !== null) {
                    $state = json_decode($progress, true, flags: JSON_THROW_ON_ERROR);
                    $state['retrying'] = true;
                    $query->update(['progress' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()->utc()]);
                }
                report($failure);
            }
        }
    }

    /** A single bounded page. The caller serializes advances for the workspace. */
    public function advance(string $workspaceId): void
    {
        $workspace = DB::table('fms_workspaces')->where('public_id', $workspaceId)->first();
        if (! $workspace) {
            return;
        }
        $root = trim((string) $workspace->storage_root, '/');
        if (! preg_match('~\A[a-zA-Z0-9][a-zA-Z0-9/_-]*\z~', $root)) {
            return;
        }
        $disk = Storage::disk($workspace->disk);
        $config = config('filesystems.disks.'.$workspace->disk, []);
        $scope = hash('sha256', json_encode([$workspace->public_id, $workspace->disk, $root,
            array_intersect_key($config, array_flip(['driver', 'root', 'bucket', 'endpoint', 'prefix']))], JSON_THROW_ON_ERROR));
        $previous = DB::table('fms_admin_storage_checks')->where('workspace_id', $workspace->id)->first();
        $state = $previous?->scope_hash === $scope ? json_decode($previous->progress, true, flags: JSON_THROW_ON_ERROR) : null;
        if ($state && $state['phase'] === 'complete' && now()->utc()->diffInHours(Carbon::parse($previous->updated_at, 'UTC'), true) < 24) {
            return;
        }
        if (! $state || $state['phase'] === 'complete') {
            $state = [
                'phase' => 'originals', 'after' => null, 'startedAt' => now()->utc()->toIso8601String(),
                'upperVersion' => DB::table('fms_asset_versions as v')->join('fms_entries as e', 'e.id', '=', 'v.entry_id')
                    ->where('e.workspace_id', $workspace->id)->where('e.source_kind', 'managed')->max('v.id'),
                'upperRendition' => DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
                    ->where('e.workspace_id', $workspace->id)->where('r.owned', true)->max('r.id'),
                'checked' => 0, 'missing' => 0, 'unableToVerify' => 0,
                'orphanCandidates' => $disk instanceof AwsS3V3Adapter ? 0 : null, 'listedBytes' => $disk instanceof AwsS3V3Adapter ? 0 : null,
            ];
        }
        if (in_array($state['phase'], ['listing', 'listing_renditions'], true) && $disk instanceof AwsS3V3Adapter) {
            $state = $this->listManaged($workspace, $root, $disk, $state);
        } else {
            $state = $this->checkRegistered($workspace, $state);
            if ($state['phase'] === 'listing' && ! ($disk instanceof AwsS3V3Adapter)) {
                $state['phase'] = 'complete';
            }
        }
        unset($state['retrying']);
        DB::table('fms_admin_storage_checks')->upsert([[
            'workspace_id' => $workspace->id, 'scope_hash' => $scope,
            'progress' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()->utc(),
        ]], ['workspace_id'], ['scope_hash', 'progress', 'updated_at']);
    }

    private function checkRegistered(object $workspace, array $state): array
    {
        $original = $state['phase'] === 'originals';
        $query = $original
            ? DB::table('fms_asset_versions as o')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fms_original_retirements as retired')
                ->whereColumn('retired.version_id', 'o.id')->whereNotNull('retired.deleted_at'))
            : DB::table('fms_renditions as o')->where('o.owned', true)->whereNotNull('o.object_key')->whereNotNull('o.disk');
        $upper = $state[$original ? 'upperVersion' : 'upperRendition'];
        $scoped = $query->join('fms_entries as e', 'e.id', '=', 'o.entry_id')->where('e.workspace_id', $workspace->id)
            ->where('e.source_kind', 'managed');
        $columns = ['o.id', 'o.disk', 'o.object_key'];
        $rows = (clone $scoped)->where('o.id', '<=', $upper ?? ($original ? '' : 0))
            ->when($state['after'] !== null, fn ($q) => $q->where('o.id', '>', $state['after']))
            ->orderBy('o.id')->limit(12)->get($columns);
        $missing = [];
        foreach ($rows as $object) {
            try {
                if (! Storage::disk($object->disk)->fileExists($object->object_key)) {
                    $missing[$object->id] = $object;
                }
            } catch (\Throwable) {
                $state['unableToVerify']++;
            }
            $state['checked']++;
            $state['after'] = $object->id;
        }
        if ($missing !== []) {
            // A replacement may have published a different key while the adapter checked the old one.
            $current = $scoped->whereIn('o.id', array_keys($missing))->get($columns);
            foreach ($current as $object) {
                $candidate = $missing[$object->id];
                $state['missing'] += (int) ($object->disk === $candidate->disk && $object->object_key === $candidate->object_key);
            }
        }
        if ($rows->count() < 12) {
            $state['after'] = null;
            $state['phase'] = $original ? 'renditions' : 'listing';
        }

        return $state;
    }

    private function listManaged(object $workspace, string $root, AwsS3V3Adapter $disk, array $state): array
    {
        $original = $state['phase'] === 'listing';
        $group = $original ? 'originals' : 'renditions';
        $prefix = rtrim($disk->path($root.'/'.$workspace->public_id.'/'.$group.'/'), '/').'/';
        $diskRoot = $disk->path('');
        $request = ['Bucket' => $disk->getConfig()['bucket'], 'Prefix' => $prefix, 'MaxKeys' => 200];
        $cursor = $state['after'];
        if ($cursor !== null) {
            $request['ContinuationToken'] = $cursor;
        }
        $result = $disk->getClient()->listObjectsV2($request);
        $next = ($result['IsTruncated'] ?? false) ? ($result['NextContinuationToken'] ?? null) : null;
        if (($result['IsTruncated'] ?? false) && (! is_string($next) || $next === '' || $next === $cursor)) {
            throw new \RuntimeException('Storage returned an invalid continuation.');
        }
        $candidates = [];
        $before = now()->subDay()->getTimestamp();
        foreach ($result['Contents'] ?? [] as $object) {
            $key = $object['Key'] ?? '';
            if (! str_starts_with($key, $prefix) || ! str_starts_with($key, $diskRoot) || str_ends_with($key, '/')) {
                continue;
            }
            $state['listedBytes'] += (int) ($object['Size'] ?? 0);
            if (($object['LastModified'] ?? null) instanceof \DateTimeInterface && $object['LastModified']->getTimestamp() < $before) {
                $candidates[] = substr($key, strlen($diskRoot));
            }
        }
        if ($candidates !== []) {
            $known = $original
                ? DB::table('fms_asset_versions as v')->join('fms_entries as e', 'e.id', '=', 'v.entry_id')
                    ->where('e.workspace_id', $workspace->id)->where('v.disk', $workspace->disk)->whereIn('v.object_key', $candidates)->pluck('v.object_key')
                    ->merge(DB::table('fms_upload_attempts')->where('workspace_public_id', $workspace->public_id)
                        ->where('disk', $workspace->disk)->whereIn('object_key', $candidates)->pluck('object_key'))
                    ->merge(DB::table('fms_upload_sessions')->where('workspace_id', $workspace->id)
                        ->where('disk', $workspace->disk)->whereIn('object_key', $candidates)->pluck('object_key'))
                : DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
                    ->where('e.workspace_id', $workspace->id)->where('r.disk', $workspace->disk)->whereIn('r.object_key', $candidates)->pluck('r.object_key')
                    ->merge(DB::table('fms_retired_renditions')->where('workspace_id', $workspace->id)
                        ->where('disk', $workspace->disk)->whereIn('object_key', $candidates)->pluck('object_key'));
            $state['orphanCandidates'] += count(array_diff($candidates, $known->all()));
        }
        $state['after'] = $next;
        $state['phase'] = $next === null ? ($original ? 'listing_renditions' : 'complete') : $state['phase'];

        return $state;
    }
}
