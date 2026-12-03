<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use UseFlex\MediaCore\Images\GdImageRenderer;
use UseFlex\MediaStudio\Administration\WorkspaceCapacity;
use UseFlex\MediaStudio\Identity\Principal;

final class MigrationRollbackTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($port = getenv('FMS_MIGRATION_DB_PORT')) {
            $driver = getenv('FMS_MIGRATION_DB_DRIVER') ?: 'mysql';
            $app['config']->set('database.connections.testing', [
                'driver' => $driver, 'host' => '127.0.0.1', 'port' => (int) $port,
                'database' => 'studio_ci', 'username' => 'studio', 'password' => 'studio-test',
                'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true,
            ]);
        }
    }

    public function test_all_migrations_can_roll_back_and_reapply_without_dropping_host_tables(): void
    {
        $database = __DIR__.'/../packages/laravel/database/';
        $core = glob($database.'migrations/*.php');
        $optional = array_merge(...array_map(static fn (string $group) => glob($database.$group.'-migrations/*.php'), [
            'application', 'application-thumbnail', 'assistant', 'auth', 'extension', 'integration', 'intelligence', 'search',
        ]));
        foreach ($optional as $path) {
            (require $path)->up();
        }
        Schema::create('migration_fixture', fn (Blueprint $table) => $table->string('value'));
        DB::table('migration_fixture')->insert(['value' => 'host-data']);
        $migrations = [...$core, ...$optional];
        foreach (array_reverse($migrations) as $path) {
            (require $path)->down();
        }
        self::assertFalse(Schema::hasTable('fms_workspaces'));
        self::assertSame('host-data', DB::table('migration_fixture')->value('value'));

        // An existing installation can contain more memberships than a single backfill batch.
        (require $core[0])->up();
        $workspace = DB::table('fms_workspaces')->insertGetId([
            'public_id' => (string) Str::ulid(), 'name' => 'Legacy library', 'disk' => 'studio-test', 'storage_root' => 'fixture',
        ]);
        $members = [];
        for ($member = 0; $member < 513; $member++) {
            $members[] = ['workspace_id' => $workspace, 'principal_type' => 'user', 'principal_id' => 'legacy/'.$member.'-é', 'role' => 'viewer'];
        }
        DB::table('fms_memberships')->insert($members);
        foreach (array_slice($migrations, 1) as $path) {
            (require $path)->up();
        }
        $keys = DB::table('fms_memberships')->orderBy('id')->pluck('principal_key')->all();
        self::assertSame(array_map(static fn (array $row) => (new Principal('user', $row['principal_id']))->key(), $members), $keys);
        self::assertTrue(Schema::hasColumn('fms_entries', 'revision'));
        self::assertTrue(Schema::hasColumn('fms_entries', 'thumbnail_state'));
        self::assertTrue(Schema::hasIndex('fms_upload_sessions', 'fms_session_remote_cleanup'));
        self::assertTrue(Schema::hasIndex('fms_renditions', 'fms_rendition_state_cursor'));
        $workspace = $this->workspace();
        $this->getJson($this->url($workspace))->assertOk()->assertJsonCount(0, 'items');
        $this->artisan('media-studio:renditions:reconcile', ['--images' => true])->assertSuccessful();
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true])->assertSuccessful();
        config()->set('media-studio.processing.native.image_execution', 'command');
        $this->artisan('media-studio:renditions:reconcile')->assertSuccessful();
        self::assertSame(514, DB::table('fms_memberships')->count());

        if (DB::getDriverName() === 'mysql') {
            $this->assertCapacityUsesCurrentSnapshot($workspace);
        }

        if (function_exists('imagepng')) {
            config()->set('media-studio.administration.enabled', false);
            $file = $this->withHeader('Idempotency-Key', 'migration-renditions-check')->postJson($this->url($workspace, 'uploads'), [
                'file' => UploadedFile::fake()->image('thumbnail-check.png', 640, 320),
            ])->assertCreated()->json();
            self::assertSame(2, DB::table('fms_renditions')->where('version_id', $file['versionId'])->where('state', 'queued')->count());
            if (GdImageRenderer::supports('webp')) {
                config()->set('media-studio.processing.native.driver', 'gd');
                $preview = DB::table('fms_renditions')->where('version_id', $file['versionId'])->where('preset', 'preview-v1');
                $preview->update(['state' => 'processing', 'attempts' => 3, 'lease_expires_at' => now()->subMinute()]);
                $this->artisan('media-studio:renditions:reconcile', ['--run' => true, '--workspace' => $workspace])->assertSuccessful();
                $this->getJson($this->url($workspace, 'entries/'.$file['id']))->assertOk()
                    ->assertJsonPath('thumbnailState', 'ready')->assertJsonPath('previewState', 'failed');
                self::assertSame('processing_attempts_exhausted', $preview->value('failure_code'));
                self::assertSame(0, DB::table('fms_retired_renditions')->count());
            }
        }

        foreach (array_reverse($migrations) as $path) {
            (require $path)->down();
        }
        self::assertSame('host-data', DB::table('migration_fixture')->value('value'));
        Schema::drop('migration_fixture');
    }

    private function assertCapacityUsesCurrentSnapshot(string $workspaceId): void
    {
        config()->set('media-studio.administration.enabled', true);
        $workspace = DB::table('fms_workspaces')->where('public_id', $workspaceId)->first();
        DB::table('fms_admin_workspace_limits')->insert([
            'workspace_id' => $workspace->id, 'limit_bytes' => 100, 'warning_percent' => 90,
        ]);
        config()->set('database.connections.competing', config('database.connections.testing'));
        $other = DB::connection('competing');

        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::transaction(function () use ($workspace, $other): void {
                $activeFiles = DB::table('fms_entries')->where('workspace_id', $workspace->id)->whereNull('trashed_at');
                self::assertSame(0, (int) $activeFiles->sum('size_bytes'));

                $other->transaction(function () use ($workspace, $other): void {
                    $other->table('fms_workspaces')->where('id', $workspace->id)->lockForUpdate()->first(['id']);
                    $other->table('fms_entries')->insert([
                        'workspace_id' => $workspace->id,
                        'public_id' => (string) Str::ulid(),
                        'parent_scope' => 0,
                        'kind' => 'file',
                        'sort_group' => 1,
                        'source_kind' => 'managed',
                        'size_bytes' => 80,
                        'name' => 'Competing upload',
                        'normalized_name' => 'competing upload',
                    ]);
                });

                DB::table('fms_workspaces')->where('id', $workspace->id)->lockForUpdate()->first(['id']);
                self::assertSame(0, (int) $activeFiles->sum('size_bytes'));
                $capacity = app(WorkspaceCapacity::class);
                self::assertFalse($capacity->allowsPublication($workspace, 30));
                self::assertTrue($capacity->allowsPublication($workspace, 20));
            });
        } finally {
            DB::purge('competing');
        }
    }
}
