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
        $now = now();
        $expired = DB::table('fms_archive_jobs')->where('expires_at', '<=', $now)
            ->where(fn ($query) => $query->where('state', '!=', 'processing')
                ->orWhere('updated_at', '<=', $now->copy()->subMinutes(ArchiveStorage::RECOVERY_MINUTES)))
            ->where(fn ($query) => $query->whereNull('next_cleanup_at')->orWhere('next_cleanup_at', '<=', $now));
        $rows = (clone $expired)->orderBy('expires_at')->orderBy('id')->limit($limit)
            ->get(['id', 'disk', 'object_key', 'lease_token']);
        $failures = 0;
        foreach ($rows as $row) {
            $candidate = (clone $expired)->where('id', $row->id)->where('lease_token', $row->lease_token)
                ->where('object_key', $row->object_key);
            if ($row->object_key === null) {
                $candidate->delete();

                continue;
            }

            // Claim before contacting storage. A failed or interrupted deletion
            // leaves the exact object key for the next eligible pass.
            $retryAt = now()->addMinutes(5);
            if ($candidate->update(['next_cleanup_at' => $retryAt]) !== 1) {
                continue;
            }
            try {
                ArchiveStorage::delete($row->id, $row->disk, $row->object_key);
                DB::table('fms_archive_jobs')->where('id', $row->id)->where('lease_token', $row->lease_token)
                    ->where('object_key', $row->object_key)->where('next_cleanup_at', $retryAt)->delete();
            } catch (\Throwable $error) {
                report($error);
                $failures++;
            }
        }
        if ($failures > 0) {
            $this->error($failures.' archive objects could not be deleted and remain scheduled for cleanup.');
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
