<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sources;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use UseFlex\MediaStudio\Identity\Principal;

final class DiskSourceAccess
{
    public function filterVisible(object $workspace, Principal $principal, array $rows): array
    {
        $external = array_filter($rows, fn ($row) => ($row->source_kind ?? 'managed') === 'disk');
        if ($external === []) {
            return $rows;
        }
        $mappings = DB::table('fms_disk_sources')->where('workspace_id', $workspace->id)->whereIntegerInRaw('entry_id', array_column($external, 'id'))->whereNull('missing_at')
            ->get(['entry_id', 'mount_key', 'mount_revision'])->groupBy('mount_key');
        $allowed = [];
        foreach ($mappings as $key => $members) {
            $mount = DiskMount::find((string) $key);
            if ($mount !== null && $mount->allows($workspace, $principal)) {
                $revision = $mount->revision();
                foreach ($members as $member) {
                    if ($member->mount_revision === $revision) {
                        $allowed[$member->entry_id] = true;
                    }
                }
            }
        }

        return array_values(array_filter($rows, fn ($row) => ($row->source_kind ?? 'managed') !== 'disk' || isset($allowed[$row->id])));
    }

    public function original(object $workspace, Principal $principal, object $entry): void
    {
        // A mutable path cannot serve a historical version. Read the mapping and live version together.
        $mapping = DB::table('fms_disk_sources as source')->join('fms_entries as entry', 'entry.id', '=', 'source.entry_id')
            ->where('source.workspace_id', $workspace->id)->where('entry.workspace_id', $workspace->id)
            ->where('source.entry_id', $entry->id)->where('entry.source_kind', 'disk')->whereNull('source.missing_at')
            ->first(['source.mount_key', 'source.mount_revision', 'source.object_key', 'source.modified_at', 'entry.current_version_id']);
        abort_if($mapping === null || $mapping->current_version_id !== $entry->current_version_id, 404);
        $mount = DiskMount::find($mapping->mount_key);
        abort_unless($mount !== null && $mapping->mount_revision === $mount->revision() && $mount->allows($workspace, $principal), 404);
        abort_unless($mount->config['disk'] === $entry->disk && $mount->path($entry->object_key) === $mapping->object_key, 404);
        $disk = Storage::disk($entry->disk);
        $metadata = DiskObjectMetadata::read($disk, $entry->object_key, includeMime: false);
        abort_unless($metadata['size'] === (int) $entry->size_bytes && $metadata['modified'] === (int) $mapping->modified_at, 404);
    }
}
