<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use UseFlex\MediaStudio\MediaStudioServiceProvider;

final class SchemaCheckTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MediaStudioServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
    }

    public function test_upgrade_detects_missing_governance_migrations_and_accepts_published_timestamps(): void
    {
        $directory = __DIR__.'/../packages/laravel/database/migrations';
        $files = $this->app->make(Migrator::class)->getMigrationFiles($directory);
        $previous = array_filter($files, static fn (string $name): bool => $name < '2026_11_30_',
            ARRAY_FILTER_USE_KEY);

        $this->artisan('media-studio:schema:check')->assertFailed();
        $this->artisan('migrate', ['--realpath' => true, '--path' => array_values($previous)])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('fms_asset_rights'));
        $this->assertFalse(Schema::hasColumn('fms_shares', 'pinned_version_id'));
        $this->artisan('media-studio:schema:check')
            ->expectsOutputToContain('2026_11_30_000001_add_share_review_decisions')
            ->expectsOutputToContain('2026_11_30_000003_create_asset_rights')
            ->assertFailed();
        $this->assertFalse(Schema::hasTable('fms_asset_rights'));

        $this->artisan('migrate', ['--realpath' => true, '--path' => [$directory]])->assertSuccessful();
        DB::table('migrations')->where('migration', '2026_11_30_000003_create_asset_rights')
            ->update(['migration' => '2027_01_01_180000_create_asset_rights']);

        $this->assertTrue(Schema::hasTable('fms_asset_rights'));
        $this->assertTrue(Schema::hasColumn('fms_shares', 'pinned_version_id'));
        $this->artisan('media-studio:schema:check')->assertSuccessful();
    }
}
