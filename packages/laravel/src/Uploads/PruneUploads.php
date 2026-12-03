<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Uploads;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneUploads extends Command
{
    protected $signature = 'media-studio:uploads:prune {--limit=100 : Maximum sessions per invocation}';

    protected $description = 'Remove staging parts for cancelled, completed or expired upload sessions in bounded batches.';

    public function handle(UploadSessions $uploads): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $now = now();
        $eligible = DB::table('fms_upload_sessions')->whereNull('cleaned_at')
            ->where(fn ($query) => $query->whereNull('next_cleanup_at')->orWhere('next_cleanup_at', '<=', $now))
            ->where(function ($query) use ($now): void {
                $query->where(fn ($q) => $q->whereIn('state', ['uploading', 'initializing'])->where('expires_at', '<=', $now))
                    ->orWhere(fn ($q) => $q->where('state', 'finalizing')->where('lease_expires_at', '<=', $now)
                        ->where(fn ($q) => $q->where('transport', 'local')->orWhere('expires_at', '<=', $now)))
                    ->orWhereIn('state', ['completed', 'cancelled', 'expired']);
            });
        $ids = (clone $eligible)->orderBy('id')->limit($limit)->pluck('id');
        $cleaned = $failures = 0;
        foreach ($ids as $id) {
            try {
                $row = DB::transaction(function () use ($eligible, $id): ?object {
                    $row = (clone $eligible)->where('id', $id)->lockForUpdate()->first();
                    if ($row === null) {
                        return null;
                    }
                    $changes = ['next_cleanup_at' => now()->addMinutes(5)];
                    if (in_array($row->state, ['uploading', 'initializing', 'finalizing'], true)) {
                        $changes += ['state' => 'expired', 'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => now()];
                        $row->state = 'expired';
                    }
                    DB::table('fms_upload_sessions')->where('id', $id)->update($changes);

                    return $row;
                }, 3);
                if ($row !== null && $uploads->cleanup($row)) {
                    $cleaned++;
                }
            } catch (\Throwable $error) {
                report($error);
                $failures++;
            }
        }
        $this->info('Cleaned '.$cleaned.' upload sessions.');
        if ($failures > 0) {
            $this->error($failures.' sessions could not be cleaned and remain scheduled for retry.');
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
