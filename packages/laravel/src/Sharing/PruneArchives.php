<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneArchives extends Command
{
    protected $signature = 'media-studio:prune-archives {--limit=100}';

    protected $description = 'Delete expired prepared archives in bounded batches.';

    public function handle(): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $expired = DB::table('fms_archive_jobs')->where('expires_at', '<=', now())
            ->where(fn ($query) => $query->where('state', '!=', 'processing')
                ->orWhere('updated_at', '<=', now()->subMinutes(ArchiveStorage::RECOVERY_MINUTES)));
        $rows = (clone $expired)->orderBy('expires_at')->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            if ($row->object_key !== null) {
                try {
                    ArchiveStorage::delete($row->id, $row->disk, $row->object_key);
                } catch (\Throwable $error) {
                    report($error);
                    $this->error('Unable to delete expired archive; record preserved.');

                    continue;
                }
            }
            (clone $expired)->where('id', $row->id)->where('lease_token', $row->lease_token)->delete();
        }

        return self::SUCCESS;
    }
}
