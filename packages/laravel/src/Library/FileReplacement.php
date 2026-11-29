<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Library;

use Illuminate\Support\Facades\DB;

final readonly class FileReplacement
{
    public function __construct(public int $entryId, public int $revision, public string $name) {}

    public function resolve(object $workspace): object
    {
        $entry = DB::table('fms_entries')->where('workspace_id', $workspace->id)
            ->where('id', $this->entryId)->where('kind', 'file')->where('source_kind', 'managed')
            ->whereNull('trashed_at')->whereNull('purging_at')->lockForUpdate()->first();
        abort_unless($entry !== null && $entry->current_version_id !== null
            && (int) $entry->revision === $this->revision && $entry->name === $this->name, 409, 'The file changed. Reload before replacing it.');

        return DB::table('fms_asset_versions')->where('entry_id', $entry->id)->where('id', $entry->current_version_id)->firstOrFail();
    }
}
