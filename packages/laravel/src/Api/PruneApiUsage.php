<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Api;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneApiUsage extends Command
{
    protected $signature = 'media-studio:api:prune';

    protected $description = 'Remove a bounded batch of expired API statistics and token history.';

    public function handle(): int
    {
        $before = now('UTC')->subDays(90)->toDateString();
        $rows = DB::table('fms_api_usage')->where('day', '<', $before)
            ->orderBy('day')->orderBy('token_id')->orderBy('shard')->limit(1000)->get(['token_id', 'day', 'shard']);
        // Delete the exact selected primary keys, in portable groups below
        // SQLite's parameter and expression limits.
        foreach ($rows->chunk(100) as $batch) {
            DB::table('fms_api_usage')->where(function ($query) use ($batch): void {
                foreach ($batch->groupBy('day') as $day => $daily) {
                    $query->orWhere(fn ($query) => $query->where('day', $day)->where(function ($query) use ($daily): void {
                        foreach ($daily->groupBy('token_id') as $token => $shards) {
                            $query->orWhere(fn ($query) => $query->where('token_id', $token)
                                ->whereIntegerInRaw('shard', $shards->pluck('shard')->all()));
                        }
                    }));
                }
            })->delete();
        }
        $ids = DB::table('fms_api_tokens')->where('expires_at', '<', $before)->orderBy('expires_at')->limit(500)->pluck('id');
        DB::table('fms_api_tokens')->whereIn('id', $ids)->delete();
        $this->info('API retention batch completed.');

        return self::SUCCESS;
    }
}
