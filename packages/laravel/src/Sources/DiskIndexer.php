<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sources;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Navigation\NavigationChanges;

/** Imports a bounded manifest page; never scans storage on a browse request. */
final class DiskIndexer
{
    public function importPage(Principal $principal, string $workspaceId, string $mountKey, array $paths, bool $apply = false, ?callable $beforePublish = null, ?callable $afterPublish = null): array
    {
        abort_unless(count($paths) >= 1 && count($paths) <= 120, 422);
        $mount = DiskMount::find($mountKey);
        abort_if($mount === null, 404);
        $workspace = $this->workspace($principal, $workspaceId);
        abort_unless($workspace->role === 'owner' || $workspace->role === 'admin', 403);
        abort_unless($mount->allows($workspace, $principal), 403);
        $disk = Storage::disk($mount->config['disk']);
        $records = [];
        $root = hash('sha256', "folder\0");
        $folders = [$root => ['path' => '', 'label' => null, 'parent' => null]];
        $prefixLength = strlen(trim((string) ($mount->config['prefix'] ?? ''), '/'));
        foreach ($paths as $path) {
            abort_unless(is_string($path), 422);
        }
        foreach (array_unique($paths) as $path) {
            $path = $mount->path($path);
            $segments = explode('/', ltrim(substr($path, $prefixLength), '/'));
            $name = array_pop($segments);
            abort_unless(mb_strlen($name) <= 191, 422, 'The source filename is too long.');
            abort_unless(count($segments) <= 32, 422, 'The source directory is too deep.');
            $parent = $root;
            $directory = '';
            foreach ($segments as $segment) {
                $directory .= ($directory === '' ? '' : '/').$segment;
                $hash = hash('sha256', "folder\0".$directory);
                $folders[$hash] ??= ['path' => $directory, 'label' => $segment, 'parent' => $parent];
                $parent = $hash;
            }

            $metadata = DiskObjectMetadata::read($disk, $path);
            abort_unless(strlen($metadata['mime']) <= 160, 422);
            $records[hash('sha256', "file\0".$path)] = [
                'path' => $path, 'name' => $name, 'parent' => $parent, ...$metadata,
            ];
        }
        if (! $apply) {
            return ['inspected' => count($records), 'imported' => 0];
        }

        return DB::transaction(function () use ($principal, $workspaceId, $mount, $folders, $records, $beforePublish, $afterPublish): array {
            $workspace = $this->workspace($principal, $workspaceId, true);
            abort_unless(in_array($workspace->role, ['owner', 'admin'], true) && $mount->allows($workspace, $principal), 403);
            if ($beforePublish !== null) {
                $beforePublish();
            }

            $mappings = $this->mappings($workspace, $mount, [...array_keys($folders), ...array_keys($records)]);
            $revision = $mount->revision();
            $folderIds = [];
            $changed = false;
            foreach ($folders as $hash => $folder) {
                $parent = $folder['parent'] === null ? null : $folderIds[$folder['parent']];
                $mapping = $mappings[$hash] ?? null;
                $folderIds[$hash] = $this->folder($workspace, $mount, $revision, $hash, $folder, $parent, $mapping);
                $changed = $changed || $mapping === null || $mapping->mount_revision !== $revision;
            }
            foreach ($records as $hash => $record) {
                $written = $this->file($workspace, $mount, $revision, $hash, $folderIds[$record['parent']], $record, $mappings[$hash] ?? null);
                $changed = $changed || $written;
            }
            if ($changed) {
                app(NavigationChanges::class)->record((int) $workspace->id, 'source', []);
            }

            if ($afterPublish !== null) {
                $afterPublish();
            }

            return ['inspected' => count($records), 'imported' => count($records)];
        }, 3);
    }

    private function workspace(Principal $principal, string $workspaceId, bool $lock = false): object
    {
        $identity = DB::table('fms_workspaces')->where('public_id', $workspaceId)->first(['tenant_type', 'tenant_id', 'tenant_key']);
        abort_if($identity === null, 404);

        return app(WorkspaceAccess::class)->resolveForWorker($principal, $workspaceId, TenantIdentity::fromWorkspace($identity), write: true, lock: $lock, operation: 'sources.sync');
    }

    /** @param list<string> $hashes @return array<string, object> */
    private function mappings(object $workspace, DiskMount $mount, array $hashes): array
    {
        $base = DB::table('fms_disk_sources as s')->join('fms_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.workspace_id', $workspace->id)->where('e.workspace_id', $workspace->id)->where('s.mount_key', $mount->key);
        $mappings = [];
        foreach (array_chunk($hashes, 450) as $batch) {
            $rows = (clone $base)->whereIn('s.path_hash', $batch)->get([
                's.id', 's.path_hash', 's.entry_id', 's.mount_revision', 's.modified_at',
                's.missing_since', 's.missing_at', 's.missing_checks', 'e.size_bytes',
            ]);
            foreach ($rows as $row) {
                $mappings[$row->path_hash] = $row;
            }
        }

        return $mappings;
    }

    private function folder(object $workspace, DiskMount $mount, string $revision, string $hash, array $folder, ?int $parent, ?object $mapping): int
    {
        if ($mapping !== null) {
            if ($mapping->mount_revision !== $revision) {
                DB::table('fms_disk_sources')->where('id', $mapping->id)->update(['mount_revision' => $revision]);
            }

            return (int) $mapping->entry_id;
        }

        $name = $folder['label'] ?? ((string) ($mount->config['label'] ?? 'Existing files').' · '.$mount->key);
        abort_unless(mb_strlen($name) <= 191, 422);
        $entry = DB::table('fms_entries')->insertGetId(['public_id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'parent_id' => $parent, 'parent_scope' => $parent ?? 0, 'name' => $name, 'normalized_name' => mb_strtolower($name), 'kind' => 'folder', 'sort_group' => 0, 'source_kind' => 'disk', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('fms_disk_sources')->insert(['workspace_id' => $workspace->id, 'mount_key' => $mount->key, 'path_hash' => $hash, 'object_key' => $folder['path'], 'mount_revision' => $revision, 'entry_id' => $entry]);

        return $entry;
    }

    private function file(object $workspace, DiskMount $mount, string $revision, string $hash, int $parent, array $record, ?object $mapping): bool
    {
        $available = ['missing_since' => null, 'missing_at' => null, 'missing_checks' => 0];
        if ($mapping !== null && $mapping->mount_revision === $revision
            && (int) $mapping->modified_at === $record['modified'] && (int) $mapping->size_bytes === $record['size']) {
            if ($mapping->missing_since !== null || $mapping->missing_at !== null || (int) $mapping->missing_checks !== 0) {
                DB::table('fms_disk_sources')->where('id', $mapping->id)->update($available);

                return true;
            }

            return false;
        }
        $version = (string) Str::ulid();
        $values = ['parent_id' => $parent, 'parent_scope' => $parent, 'kind' => 'file', 'sort_group' => 1, 'name' => $record['name'], 'normalized_name' => mb_strtolower($record['name']), 'media_type' => substr(explode('/', $record['mime'])[0], 0, 24), 'mime_type' => $record['mime'], 'size_bytes' => $record['size'], 'source_kind' => 'disk', 'current_version_id' => $version, 'updated_at' => now(), 'thumbnail_state' => 'none', 'preview_state' => 'none'];
        if ($mapping === null) {
            $id = DB::table('fms_entries')->insertGetId([...$values, 'public_id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'created_at' => now()]);
            DB::table('fms_disk_sources')->insert(['workspace_id' => $workspace->id, 'mount_key' => $mount->key, 'path_hash' => $hash, 'object_key' => $record['path'], 'mount_revision' => $revision, 'modified_at' => $record['modified'], 'entry_id' => $id]);
        } else {
            $id = $mapping->entry_id;
            DB::table('fms_entries')->where('id', $id)->update([...$values, 'revision' => DB::raw('revision + 1')]);
            DB::table('fms_disk_sources')->where('id', $mapping->id)->update(['mount_revision' => $revision, 'modified_at' => $record['modified'], ...$available]);
        }
        DB::table('fms_asset_versions')->insert(['id' => $version, 'entry_id' => $id, 'disk' => $mount->config['disk'], 'object_key' => $record['path'], 'sha256' => null, 'size_bytes' => $record['size'], 'mime_type' => $record['mime'], 'created_at' => now()]);

        return true;
    }
}
