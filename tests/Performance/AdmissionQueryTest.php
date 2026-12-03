<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests\Performance;

use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Search\ContentAdmission;
use UseFlex\MediaStudio\Tests\TestCase;
use UseFlex\MediaStudio\Uploads\S3Multipart;

final class AdmissionQueryTest extends TestCase
{
    public function test_staging_reservation_uses_indexed_ranges_with_a_million_session_rows(): void
    {
        if (getenv('FMS_ADMISSION_BENCHMARK') !== '1') {
            $this->markTestSkipped('Enable FMS_ADMISSION_BENCHMARK=1 for the large admission fixtures.');
        }
        $this->freezeTime();
        $workspace = $this->workspace();
        $id = DB::table('fms_workspaces')->value('id');
        $this->configureUploads();
        DB::statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 1000000)
            INSERT INTO fms_upload_sessions (public_id, workspace_id, principal_key, key_hash, fingerprint, name, size_bytes,
                chunk_bytes, part_count, state, expires_at, transport, provider_upload_id)
            SELECT printf('%026d', i), ?, 'historical-user', printf('%064d', i), 'test', 'file.txt', 10, 65536, 1,
                CASE WHEN i % 10000 = 0 THEN 'uploading' ELSE 'cancelled' END,
                CASE WHEN i % 10000 = 0 THEN ? ELSE ? END,
                CASE WHEN i % 17000 = 0 THEN ? ELSE 'local' END,
                CASE WHEN i % 17000 = 0 THEN printf('provider-%d', i) END FROM n",
            [$id, now()->addHour()->toDateTimeString(), now()->subHour()->toDateTimeString(), S3Multipart::TRANSPORT]);
        DB::statement('CREATE INDEX fms_benchmark_reserved_old ON fms_upload_sessions (workspace_id, cleaned_at)');
        DB::statement('ANALYZE');

        DB::enableQueryLog();
        try {
            // The request only runs the admission reads. Its one-byte upload would exceed the one-byte budget.
            $this->postJson($this->url($workspace, 'upload-sessions'), [
                'name' => 'benchmark.txt', 'size' => 1, 'key' => 'benchmark-reservation',
            ])->assertTooManyRequests()->assertJsonPath('message', 'Workspace upload staging capacity is reserved by other uploads.');
            $query = collect(DB::getQueryLog())->first(fn (array $log): bool => str_contains($log['query'], 'as "reservations"'));
        } finally {
            DB::disableQueryLog();
        }
        $baseline = 'SELECT SUM(size_bytes) AS aggregate FROM fms_upload_sessions INDEXED BY fms_benchmark_reserved_old
            WHERE workspace_id = ? AND cleaned_at IS NULL AND
                ((state IN (?, ?, ?) AND expires_at > ?) OR (transport = ? AND provider_upload_id IS NOT NULL))';
        $old = $this->measure($baseline, [$id, 'uploading', 'initializing', 'finalizing', now(), S3Multipart::TRANSPORT]);
        $new = $this->measure($query['query'], $query['bindings']);
        self::assertSame(1530, $new['rows']);
        self::assertSame($old['rows'], $new['rows']);
        self::assertStringContainsString('fms_session_active_bytes', $new['plan']);
        self::assertStringContainsString('fms_session_remote_cleanup', $new['plan']);
        fwrite(STDOUT, json_encode(['sessions' => 1000000, 'old' => $old, 'new' => $new], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_content_admission_looks_up_pending_states_instead_of_scanning_finished_jobs(): void
    {
        if (getenv('FMS_ADMISSION_BENCHMARK') !== '1') {
            $this->markTestSkipped('Enable FMS_ADMISSION_BENCHMARK=1 for the large admission fixtures.');
        }
        foreach (glob(__DIR__.'/../../packages/laravel/database/search-migrations/*.php') as $path) {
            (require $path)->up();
        }
        $this->workspace();
        $workspace = DB::table('fms_workspaces')->value('id');
        $stamp = now()->toDateTimeString();
        DB::statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 100000)
            INSERT INTO fms_entries (workspace_id, public_id, kind, sort_group, name, normalized_name, created_at, updated_at)
            SELECT ?, printf('%026d', i), 'file', 1, printf('asset-%06d', i), printf('asset-%06d', i), ?, ? FROM n",
            [$workspace, $stamp, $stamp]);
        DB::statement("INSERT INTO fms_content_jobs (version_id, entry_id, state, created_at, updated_at)
            SELECT public_id, id, CASE WHEN id % 5000 = 0 THEN 'queued' ELSE 'ready' END, ?, ? FROM fms_entries", [$stamp, $stamp]);
        DB::statement('ANALYZE');
        DB::enableQueryLog();
        try {
            self::assertFalse(app(ContentAdmission::class)->atCapacity($workspace, 100));
            self::assertTrue(app(ContentAdmission::class)->atCapacity($workspace, 20));
            $query = DB::getQueryLog()[0];
        } finally {
            DB::disableQueryLog();
        }
        $new = $this->measure($query['query'], $query['bindings']);
        self::assertSame(20, $new['rows']);
        self::assertStringContainsString('fms_content_pending_entries (state=?)', $new['plan']);

        DB::statement('DROP INDEX fms_content_pending_entries');
        DB::statement('ANALYZE');
        $old = $this->measure($query['query'], $query['bindings']);
        self::assertSame($new['rows'], $old['rows']);
        fwrite(STDOUT, json_encode(['contentJobs' => 100000, 'old' => $old, 'new' => $new], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    private function configureUploads(): void
    {
        config([
            'media-studio.upload.sessions.enabled' => true,
            'media-studio.upload.sessions.max_reserved_bytes' => 1,
        ]);
    }

    private function measure(string $sql, array $bindings): array
    {
        $times = [];
        for ($run = 0; $run < 5; $run++) {
            $start = hrtime(true);
            $result = DB::scalar($sql, $bindings);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);

        return ['rows' => (int) $result, 'medianMs' => round($times[2], 3),
            'plan' => implode(' | ', array_column(DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings), 'detail'))];
    }
}
