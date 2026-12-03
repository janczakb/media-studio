<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UseFlex\MediaStudio\CheckSchema;
use UseFlex\MediaStudio\Search\Meilisearch;
use UseFlex\MediaStudio\Uploads\ClamavUploadScanner;

final class Reports
{
    public static function recordDaily(): void
    {
        $now = now()->utc();
        $snapshot = [
            'managed_bytes' => (int) DB::table('fms_entries')->where('kind', 'file')->where('source_kind', 'managed')->whereNull('trashed_at')->sum('size_bytes'),
            'failed_renditions' => DB::table('fms_renditions')->where('state', 'failed')->count(),
        ];
        DB::table('fms_admin_daily')->upsert([['day' => $now->toDateString(), 'updated_at' => $now, ...$snapshot]],
            ['day'], ['managed_bytes', 'failed_renditions', 'updated_at']);
        DB::table('fms_admin_hourly')->upsert([['hour' => $now->copy()->startOfHour(), ...$snapshot]],
            ['hour'], ['managed_bytes', 'failed_renditions']);
        DB::table('fms_admin_hourly')->where('hour', '<', $now->copy()->subDays(3))->delete();
        $cutoff = $now->copy()->subDays(90)->toDateString();
        DB::table('fms_admin_daily')->where('day', '<', $cutoff)->delete();
        $old = DB::table('fms_admin_ai_daily')->where('day', '<', $cutoff)->orderBy('day')->orderBy('id')->limit(1000)->pluck('id');
        if ($old->isNotEmpty()) {
            DB::table('fms_admin_ai_daily')->whereIn('id', $old)->delete();
        }
    }

    public function trends(int $days): array
    {
        $cutoff = now()->utc()->startOfDay()->subDays($days - 1);
        $snapshots = DB::table('fms_admin_daily')->where('day', '>=', $cutoff->toDateString())->get()->keyBy('day');
        $bucket = DB::connection()->getDriverName() === 'sqlsrv' ? 'CAST(created_at AS date)' : 'DATE(created_at)';
        $uploads = DB::table('fms_activity')->where('created_at', '>=', $cutoff)->where('kind', 'file')
            ->whereIn('event', ['uploaded', 'guest_uploaded'])->groupByRaw($bucket)
            ->selectRaw($bucket.' AS bucket_day, COUNT(*) AS total')->pluck('total', 'bucket_day');

        return array_map(static function (int $offset) use ($cutoff, $snapshots, $uploads): array {
            $day = $cutoff->copy()->addDays($offset)->toDateString();
            $snapshot = $snapshots->get($day);

            return ['day' => $day, 'uploads' => config('media-studio.activity.enabled', true) ? (int) $uploads->get($day, 0) : null,
                'managedBytes' => $snapshot ? (int) $snapshot->managed_bytes : null,
                'failedRenditions' => $snapshot ? (int) $snapshot->failed_renditions : null];
        }, range(0, $days - 1));
    }

    public function hourlyTrends(): array
    {
        $cutoff = now()->utc()->startOfHour()->subHours(23);
        $snapshots = DB::table('fms_admin_hourly')->where('hour', '>=', $cutoff)->get()->keyBy(static fn (object $row): string =>
            \Illuminate\Support\Carbon::parse($row->hour, 'UTC')->format('Y-m-d H'));
        $bucket = match (DB::connection()->getDriverName()) {
            'pgsql' => "TO_CHAR(created_at, 'YYYY-MM-DD HH24')",
            'sqlsrv' => 'CONVERT(varchar(13), created_at, 120)',
            default => 'SUBSTR(created_at, 1, 13)', // SQLite, MySQL and MariaDB.
        };
        $uploads = DB::table('fms_activity')->where('created_at', '>=', $cutoff)->where('kind', 'file')
            ->whereIn('event', ['uploaded', 'guest_uploaded'])->groupByRaw($bucket)
            ->selectRaw($bucket.' AS bucket_hour, COUNT(*) AS total')->pluck('total', 'bucket_hour');

        return array_map(static function (int $offset) use ($cutoff, $snapshots, $uploads): array {
            $hour = $cutoff->copy()->addHours($offset);
            $key = $hour->format('Y-m-d H');
            $snapshot = $snapshots->get($key);

            return ['day' => $hour->toDateString(), 'at' => $hour->toIso8601String(),
                'uploads' => config('media-studio.activity.enabled', true) ? (int) $uploads->get($key, 0) : null,
                'managedBytes' => $snapshot ? (int) $snapshot->managed_bytes : null,
                'failedRenditions' => $snapshot ? (int) $snapshot->failed_renditions : null];
        }, range(0, 23));
    }

    public static function heartbeat(): void
    {
        Cache::store(config('media-studio.cache.store'))->put(self::key('heartbeat'), now()->toIso8601String(), 86400);
    }

    public static function probe(): void
    {
        self::heartbeat();
        $store = Cache::store(config('media-studio.cache.store'));
        $queues = self::queues();
        $checks = [
            'queue' => $queues === [] ? 'unverified' : $queues[0]['status'],
            'queues' => $queues,
            'cache' => self::check(static function () use ($store): bool {
                $key = self::key('cache-probe:'.\Illuminate\Support\Str::random(20));
                $store->put($key, true, 30);

                return $store->pull($key) === true;
            }),
            'storage' => 'unverified',
            'disks' => self::storageProbes(),
            'search' => config('media-studio.search.enabled') === true
                ? self::check(static fn (): bool => (app(Meilisearch::class)->request('GET', '/health')['status'] ?? null) === 'available') : 'disabled',
            'scanner' => match (config('media-studio.upload.quarantine.scanner')) {
                ClamavUploadScanner::class => self::check(static fn (): bool => app(ClamavUploadScanner::class)->available()),
                null, '' => 'disabled',
                default => 'unverified',
            },
        ];
        $checks['storage'] = in_array('unavailable', array_column($checks['disks'], 'status'), true)
            ? 'unavailable' : (in_array('reachable', array_column($checks['disks'], 'status'), true) ? 'reachable' : 'unverified');
        Cache::store(config('media-studio.cache.store'))->put(self::key('probes'), ['checkedAt' => now()->toIso8601String(), ...$checks], 1200);
    }

    private static function storageProbes(): array
    {
        $disks = [config('media-studio.storage.disk'), ...(array) config('media-studio.administration.health_disks', [])];
        $disks = array_slice(array_unique(array_filter($disks, static fn ($value): bool => is_string($value) && $value !== '')), 0, 8);
        $items = [];
        foreach ($disks as $disk) {
            $status = self::check(static function () use ($disk): ?bool {
                $workspace = DB::table('fms_workspaces')->where('disk', $disk)->orderByDesc('id')->value('id');
                if ($workspace === null) {
                    return null;
                }
                $sample = DB::table('fms_entries as e')->join('fms_asset_versions as v', 'v.id', '=', 'e.current_version_id')
                    ->where('e.workspace_id', $workspace)->where('e.source_kind', 'managed')->where('e.kind', 'file')
                    ->whereNull('e.trashed_at')->where('v.disk', $disk)->orderByDesc('e.id')->value('v.object_key');

                return $sample === null ? null : Storage::disk($disk)->fileExists($sample);
            });
            $items[] = ['disk' => $disk, 'status' => $status];
        }

        return $items;
    }

    private static function queues(): array
    {
        $profiles = [
            'renditions' => [config('media-studio.processing.connection'), config('media-studio.processing.queue', 'default')],
        ];
        foreach ([
            'extraction' => 'search.content',
            'analysis' => 'intelligence',
            'assistant' => 'assistant',
        ] as $name => $profile) {
            if (config('media-studio.'.$profile.'.enabled') === true) {
                $profiles[$name] = [config('media-studio.'.$profile.'.connection'), config('media-studio.'.$profile.'.queue')];
            }
        }
        $store = Cache::store(config('media-studio.cache.store'));
        $results = [];
        foreach ($profiles as $name => [$connection, $queue]) {
            $connection ??= config('queue.default');
            $queue ??= config('queue.connections.'.$connection.'.queue', 'default');
            $key = self::key('queue:'.hash('sha256', json_encode([$connection, $queue], JSON_THROW_ON_ERROR)));
            $pendingKey = $key.':pending';
            $workerEnabled = config('media-studio.administration.worker_probes') === true &&
                ! in_array(config('queue.connections.'.$connection.'.driver'), [null, 'sync', 'null'], true);
            $size = null;
            $status = self::check(static function () use ($connection, $queue, $pendingKey, $workerEnabled, $store, $key, &$size): ?bool {
                if (in_array(config('queue.connections.'.$connection.'.driver'), [null, 'sync', 'null'], true)) {
                    return null;
                }
                $backend = Queue::connection($connection);
                $size = $backend->size($queue);
                if ($workerEnabled && $store->add($pendingKey, true, 600)) {
                    try {
                        $backend->push(new QueueProbe($key, now()->timestamp), queue: $queue);
                    } catch (Throwable $failure) {
                        $store->forget($pendingKey);
                        throw $failure;
                    }
                }

                return true;
            });
            $results[] = [
                'profile' => $name, 'connection' => $connection, 'queue' => $queue, 'status' => $status,
                'size' => $size, 'workerEnabled' => $workerEnabled, 'worker' => $workerEnabled ? $store->get($key.':worker') : null,
            ];
        }

        return $results;
    }

    private static function check(callable $check): string
    {
        try {
            return match ($check()) {
                true => 'reachable',
                false => 'unavailable',
                default => 'unverified',
            };
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    public function health(Migrator $migrator): array
    {
        $heartbeat = Cache::store(config('media-studio.cache.store'))->get(self::key('heartbeat'));
        $missing = CheckSchema::missing($migrator);

        return [
            'missingMigrations' => array_values($missing),
            'schedulerHeartbeat' => $heartbeat,
            'queueDriver' => config('queue.connections.'.(config('media-studio.processing.connection') ?? config('queue.default')).'.driver'),
            'oldestQueuedAt' => Schema::hasTable('fms_renditions') ? DB::table('fms_renditions')->where('state', 'queued')->min('created_at') : null,
            'expiredLeases' => Schema::hasColumn('fms_renditions', 'lease_expires_at')
                ? DB::table('fms_renditions')->where('state', 'processing')->where('lease_expires_at', '<', now())->count() : null,
            'verifiedRestore' => self::verifiedRestore(),
            'probes' => Cache::store(config('media-studio.cache.store'))->get(self::key('probes')),
        ];
    }

    private static function verifiedRestore(): ?array
    {
        $provider = config('media-studio.administration.restore_evidence');
        if (! is_callable($provider)) {
            return null;
        }
        try {
            $result = $provider();
            if (! is_array($result) || ! is_string($result['verifiedAt'] ?? null) || ! is_bool($result['passed'] ?? null)) {
                return null;
            }

            return ['verifiedAt' => \Illuminate\Support\Carbon::parse($result['verifiedAt'])->toIso8601String(), 'passed' => $result['passed']];
        } catch (Throwable) {
            return null;
        }
    }

    public function storage(): array
    {
        $versions = DB::table('fms_asset_versions as v')->join('fms_entries as e', 'e.id', '=', 'v.entry_id')
            ->where('e.source_kind', 'managed')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fms_original_retirements as retired')
                ->whereColumn('retired.version_id', 'v.id')->whereNotNull('retired.deleted_at'));
        $summary = $versions->selectRaw('
            SUM(CASE WHEN e.trashed_at IS NULL AND v.id = e.current_version_id THEN v.size_bytes ELSE 0 END) AS originals,
            SUM(CASE WHEN e.trashed_at IS NULL AND (e.current_version_id IS NULL OR v.id <> e.current_version_id) THEN v.size_bytes ELSE 0 END) AS versions,
            SUM(CASE WHEN e.trashed_at IS NOT NULL THEN v.size_bytes ELSE 0 END) AS trash
        ')->first();

        return [
            'originals' => (int) $summary->originals,
            'versions' => (int) $summary->versions,
            'trash' => (int) $summary->trash,
            'renditions' => (int) DB::table('fms_renditions')->where('owned', true)->where('state', 'ready')->sum('size_bytes'),
            'checks' => DB::table('fms_admin_storage_checks as c')->join('fms_workspaces as w', 'w.id', '=', 'c.workspace_id')
                ->orderByDesc('c.updated_at')->limit(60)->get(['c.progress', 'c.updated_at', 'w.public_id', 'w.name', 'w.disk'])
                ->map(static function (object $row): array {
                    $progress = json_decode($row->progress, true, flags: JSON_THROW_ON_ERROR);

                    return ['workspaceId' => $row->public_id, 'workspaceName' => $row->name, 'disk' => $row->disk,
                        'updatedAt' => \Illuminate\Support\Carbon::parse($row->updated_at, 'UTC')->toIso8601String(),
                        ...array_intersect_key($progress, array_flip(['phase', 'checked', 'missing', 'unableToVerify', 'orphanCandidates', 'listedBytes', 'retrying']))];
                })->all(),
            'resumable' => (int) DB::table('fms_upload_sessions')->whereIn('state', ['uploading', 'finalizing'])->sum('received_bytes'),
        ];
    }

    public function ai(): array
    {
        $since = now()->subDays(30);
        $assistant = Schema::hasTable('fms_ai_runs') && Schema::hasTable('fms_ai_conversations');
        $analysis = Schema::hasTable('fms_image_analyses');
        $content = Schema::hasTable('fms_content_jobs');
        $groups = [];
        if ($assistant) {
            $groups = DB::table('fms_ai_runs as r')->join('fms_ai_conversations as c', 'c.id', '=', 'r.conversation_id')
                ->join('fms_workspaces as w', 'w.id', '=', 'c.workspace_id')->where('r.created_at', '>=', $since)
                ->selectRaw('w.public_id AS workspace_id, r.provider, COUNT(*) AS total')
                ->groupBy('w.public_id', 'r.provider')->orderByDesc('total')->orderBy('w.public_id')->orderBy('r.provider')
                ->limit(100)->get()->map(static fn ($row) => [
                    'workspaceId' => $row->workspace_id, 'provider' => $row->provider, 'count' => (int) $row->total,
                ])->all();
        }

        return [
            'assistant' => $assistant ? DB::table('fms_ai_runs')->where('created_at', '>=', $since)->count() : null,
            'analysis' => $analysis ? DB::table('fms_image_analyses')->where('created_at', '>=', $since)->count() : null,
            'extraction' => $content ? DB::table('fms_content_jobs')->where('created_at', '>=', $since)->count() : null,
            'assistantByProvider' => $groups,
        ];
    }

    /** @param array{int, int} $ttl */
    public static function cached(string $report, array $ttl, Closure $generate): array
    {
        $key = self::key($report);
        $cache = Cache::store(config('media-studio.cache.store'));

        // A shared lock avoids many workers rebuilding the same stale snapshot.
        return $cache->getStore() instanceof LockProvider
            ? $cache->flexible($key, $ttl, $generate, ['seconds' => $ttl[1]])
            : $cache->remember($key, $ttl[1], $generate);
    }

    public static function key(string $report): string
    {
        return config('media-studio.cache.prefix', 'fms').':administration:v2:'.$report.':'.hash('sha256', json_encode([
            config('app.key'), DB::connection()->getName(), DB::connection()->getDatabaseName(),
        ], JSON_THROW_ON_ERROR));
    }
}
