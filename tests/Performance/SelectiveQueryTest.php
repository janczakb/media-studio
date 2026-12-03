<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests\Performance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Tests\TestCase;

final class SelectiveQueryTest extends TestCase
{
    public function test_popular_tags_and_sparse_upload_events_use_selective_indexes_at_scale(): void
    {
        if (getenv('FMS_SELECTIVE_QUERY_BENCHMARK') !== '1') {
            $this->markTestSkipped('Enable FMS_SELECTIVE_QUERY_BENCHMARK=1 for the million-row fixtures.');
        }
        $workspace = $this->workspace();
        $id = DB::table('fms_workspaces')->value('id');
        $stamp = now()->toDateTimeString();
        DB::statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 100000)
            INSERT INTO fms_entries (workspace_id, public_id, kind, sort_group, name, normalized_name, created_at, updated_at)
            SELECT ?, printf('%026d', i), 'file', 1, printf('asset-%06d', i), printf('asset-%06d', i), ?, ? FROM n", [$id, $stamp, $stamp]);
        $tags = [];
        foreach (range(1, 10) as $number) {
            $name = sprintf('Tag %02d', $number);
            $tags[] = ['workspace_id' => $id, 'public_id' => (string) Str::ulid(), 'locale' => 'en', 'name' => $name, 'normalized_name' => strtolower($name)];
        }
        DB::table('fms_tags')->insert($tags);
        DB::statement('INSERT INTO fms_entry_tags (entry_id, tag_id) SELECT e.id, t.id FROM fms_entries e CROSS JOIN fms_tags t');
        self::assertSame(1000000, DB::table('fms_entry_tags')->count());
        DB::statement('ANALYZE');
        $baseline = $this->timedTagPage($workspace, legacy: true);
        $selected = $this->timedTagPage($workspace, legacy: false);
        self::assertSame(['Tag 01'], $baseline['labels']);
        self::assertSame(['Tag 01', 'Tag 02'], $selected['labels']);
        self::assertStringContainsString('fms_tag_search', $selected['plan']);
        self::assertStringContainsString('fms_tag_entries (tag_id=?)', $selected['plan']);
        self::assertStringContainsString('INTEGER PRIMARY KEY', $selected['plan']);
        self::assertStringNotContainsString('TEMP B-TREE', $selected['plan']);

        DB::statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 1000000)
            INSERT INTO fms_activity (workspace_id, public_id, entry_public_id, event_key, event, actor_type, actor_id, actor_key, name, kind, revision, created_at)
            SELECT ?, printf('%026d', i), printf('%026d', 1), printf('%064d', i),
                CASE WHEN i % 200 = 0 THEN 'uploaded' WHEN i % 250 = 0 THEN 'guest_uploaded' ELSE 'renamed' END,
                'user', 'test', 'test', 'Asset', 'file', i, ? FROM n", [$id, $stamp]);
        DB::statement('CREATE INDEX fms_benchmark_activity_baseline ON fms_activity (created_at, kind, event)');
        DB::statement('ANALYZE');
        $old = $this->measureUploadAggregate('fms_benchmark_activity_baseline', $stamp);
        $new = $this->measureUploadAggregate('fms_admin_upload_timeline', $stamp);
        self::assertSame($old['counts'], $new['counts']);
        self::assertStringContainsString('kind=? AND event=? AND created_at>?)', $new['plan']);
        fwrite(STDOUT, json_encode(['tagsLegacy' => $baseline, 'tagsManaged' => $selected, 'eventsLegacy' => $old, 'eventsIndexed' => $new], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    private function timedTagPage(string $workspace, bool $legacy): array
    {
        config(['media-studio.sources.mounts' => $legacy ? ['benchmark' => ['enabled' => false]] : []]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $labels = array_column($this->getJson($this->url($workspace, 'tags').'?limit=2')->assertOk()->json('items'), 'label');
            $elapsed = round((hrtime(true) - $start) / 1e6, 2);
            $query = collect(DB::getQueryLog())->first(fn (array $log): bool => str_contains($log['query'], 'from "fms_tags"'));
        } finally {
            DB::disableQueryLog();
            config(['media-studio.sources.mounts' => []]);
        }

        return ['labels' => $labels, 'ms' => $elapsed, 'plan' => $this->plan($query['query'], $query['bindings'])];
    }

    private function measureUploadAggregate(string $index, string $stamp): array
    {
        $sql = 'SELECT event, COUNT(*) AS total FROM fms_activity INDEXED BY '.$index.'
            WHERE kind = ? AND event IN (?, ?) AND created_at >= ? GROUP BY event';
        $bindings = ['file', 'uploaded', 'guest_uploaded', $stamp];
        $times = [];
        for ($run = 0; $run < 5; $run++) {
            $start = hrtime(true);
            $rows = DB::select($sql, $bindings);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);

        return ['counts' => array_column($rows, 'total', 'event'), 'medianMs' => round($times[2], 2), 'plan' => $this->plan($sql, $bindings)];
    }

    private function plan(string $sql, array $bindings): string
    {
        return implode(' | ', array_column(DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings), 'detail'));
    }
}
