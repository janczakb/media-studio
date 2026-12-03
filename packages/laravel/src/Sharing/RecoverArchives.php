<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RecoverArchives extends Command
{
    protected $signature = 'media-studio:recover-archives {--limit=100}';

    protected $description = 'Retry queued or interrupted archive preparation in bounded batches.';

    public function handle(DispatchArchive $dispatcher): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $cutoff = now()->subMinutes(ArchiveStorage::RECOVERY_MINUTES);
        $rows = DB::table('fms_archive_jobs')->where('expires_at', '>', now())
            ->where(function ($q) use ($cutoff): void {
                $q->where(fn ($q) => $q->where('state', 'queued')->where('updated_at', '<', now()->subMinutes(5)))
                    ->orWhere(fn ($q) => $q->where('state', 'processing')->where('updated_at', '<', $cutoff));
            })->orderBy('updated_at')->orderBy('id')->limit($limit)
            ->get(['id', 'state', 'updated_at', 'lease_token', 'disk', 'object_key']);
        $failures = 0;
        foreach ($rows as $row) {
            $lease = bin2hex(random_bytes(16));
            $claimed = DB::table('fms_archive_jobs')->where('id', $row->id)->where('state', $row->state)
                ->where('lease_token', $row->lease_token)->where('updated_at', $row->updated_at)->where('expires_at', '>', now())
                ->update(['state' => 'processing', 'lease_token' => $lease, 'updated_at' => now()]);
            if ($claimed !== 1) {
                continue;
            }
            if ($row->object_key !== null) {
                try {
                    ArchiveStorage::delete($row->id, $row->disk, $row->object_key);
                } catch (\Throwable $error) {
                    report($error);
                    $failures++;

                    continue;
                }
            }
            $released = DB::table('fms_archive_jobs')->where('id', $row->id)->where('lease_token', $lease)
                ->update(['state' => 'queued', 'lease_token' => null, 'object_key' => null, 'updated_at' => now()]);
            if ($released !== 1) {
                continue;
            }
            if (! $dispatcher->submit($row->id)) {
                $failures++;
            }
        }
        if ($failures > 0) {
            $this->error($failures.' archive operations could not be recovered in this pass.');
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
