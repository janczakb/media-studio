<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Administration\AiMetrics;
use UseFlex\MediaStudio\Administration\RenditionBatches;
use UseFlex\MediaStudio\Administration\Reports;
use UseFlex\MediaStudio\Administration\StorageCheck;
use UseFlex\MediaStudio\Identity\Principal;

final class AdministrationTest extends TestCase
{
    private const API = '/media-studio/api/v1/administration/';

    public function test_installation_access_is_opt_in_and_tenant_hosts_require_an_explicit_host_gate(): void
    {
        $this->getJson(self::API.'overview')->assertForbidden();
        $this->getJson('/media-studio/api/v1/workspaces')->assertJsonPath('canAdminister', false);

        config()->set('media-studio.administration.enabled', true);
        Gate::define('studio.administration.view', fn () => false);
        $this->getJson(self::API.'workspaces')->assertForbidden();
        $this->getJson(self::API.'activity?stream=governance')->assertForbidden();

        Gate::define('studio.administration.view', fn () => true);
        config()->set('media-studio.tenancy.resolver', 'HostTenantResolver');
        $this->getJson(self::API.'overview')->assertForbidden();
        config()->set('media-studio.administration.host_gate', 'operator');
        Gate::define('operator', fn () => true);
        Gate::define('studio.administration.activity', fn () => false);
        $this->getJson(self::API.'overview')->assertOk()->assertJsonPath('canViewActivity', false);
        $this->getJson(self::API.'activity?stream=governance')->assertForbidden();
    }

    public function test_installation_statistics_and_activity_are_bounded_and_do_not_disclose_audit_details(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $id = $this->workspace('Client media');
        $this->withHeader('Idempotency-Key', 'administration-upload-test')->postJson($this->url($id, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('asset.txt', 'hello'),
        ])->assertCreated();
        $this->getJson('/media-studio/api/v1/workspaces')->assertJsonPath('canAdminister', true);
        $this->getJson(self::API.'overview')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('workspaces', 1)->assertJsonPath('files', 1)->assertJsonPath('managedBytes', 5)
            ->assertJsonPath('fileEvents24h', 1)->assertJsonPath('canViewActivity', true);
        $this->getJson(self::API.'workspaces')->assertOk()->assertJsonPath('items.0.id', $id);
        Reports::recordDaily();
        $this->getJson(self::API.'trends?days=24h')->assertOk()->assertJsonCount(24)
            ->assertJsonPath('23.uploads', 1)->assertJsonPath('23.managedBytes', 5)->assertJsonPath('0.managedBytes', null);
        $this->getJson(self::API.'reports/storage')->assertOk()->assertJsonPath('originals', 5)->assertJsonPath('versions', 0);
        $this->getJson(self::API.'reports/ai')->assertOk()->assertJsonPath('assistant', null)->assertJsonPath('assistantByProvider', []);
        $this->getJson(self::API.'reports/health')->assertOk()->assertJsonStructure(['missingMigrations', 'schedulerHeartbeat', 'oldestQueuedAt', 'expiredLeases', 'probes']);
        $this->getJson(self::API.'jobs?state=failed')->assertOk()->assertJsonPath('items', []);
        $workspace = DB::table('fms_workspaces')->where('public_id', $id)->first();
        for ($i = 0; $i < 41; $i++) {
            app(GovernanceAudit::class)->record($workspace, new Principal('user', 'audit-actor'), 'member.added', 'member', 'fixture-member', ['private' => 'omit this']);
        }
        $first = $this->getJson(self::API.'activity?stream=governance&actorId=audit-actor')
            ->assertOk()->assertJsonCount(40, 'items')->assertJsonPath('items.0.actorId', 'audit-actor')
            ->assertJsonMissingPath('items.0.changes')->assertJsonPath('hasMore', true)->json();
        $cursor = urlencode($first['nextCursor']);
        $this->getJson(self::API.'activity?stream=governance&actorId=audit-actor&cursor='.$cursor)->assertOk()->assertJsonCount(1, 'items');
        $this->getJson(self::API.'activity?stream=governance&actorId=other&cursor='.$cursor)->assertUnprocessable();
        $this->getJson(self::API.'activity?stream=files&workspaceId='.$id)->assertOk()->assertJsonPath('items.0.workspaceId', $id)
            ->assertJsonPath('items.0.operation', 'uploaded')->assertJsonMissingPath('items.0.name');
        $timestamp = now()->toDateTimeString();
        DB::table('fms_governance_audit')->update(['occurred_at' => $timestamp]);
        DB::table('fms_activity')->update(['created_at' => $timestamp]);
        $timeline = self::API.'activity?stream=all&workspaceId='.$id;
        $merged = $this->getJson($timeline)->assertOk()->assertJsonCount(40, 'items')
            ->assertJsonPath('items.39.stream', 'governance')->json();
        $second = $this->getJson($timeline.'&cursor='.urlencode($merged['nextCursor']))
            ->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.stream', 'governance')
            ->assertJsonPath('items.1.stream', 'files')->json();
        $back = $this->getJson($timeline.'&cursor='.urlencode($second['previousCursor']))->assertOk()->json('items');
        self::assertSame($merged['items'], $back);
    }

    public function test_storage_summary_separates_current_historical_and_trashed_bytes(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $workspace = $this->workspace();
        $entries = $this->url($workspace, 'entries');
        $original = $this->withHeader('Idempotency-Key', 'storage-report-original')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('active.txt', 'old'),
        ])->assertCreated()->json();
        $this->withHeader('Idempotency-Key', 'storage-report-replacement')->postJson($entries.'/'.$original['id'].'/replace-file', [
            'revision' => $original['revision'], 'file' => UploadedFile::fake()->createWithContent('active.txt', 'current'),
        ])->assertOk();
        $trashed = $this->withHeader('Idempotency-Key', 'storage-report-trashed')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('trashed.txt', 'trash'),
        ])->assertCreated()->json();
        $this->postJson($entries.'/'.$trashed['id'].'/trash', ['revision' => $trashed['revision']])->assertOk();

        $reports = app(Reports::class);
        $summary = $reports->storage();
        self::assertSame(['originals' => 7, 'versions' => 3, 'trash' => 5],
            array_intersect_key($summary, array_flip(['originals', 'versions', 'trash'])));
        DB::table('fms_entries')->where('public_id', $original['id'])->update(['current_version_id' => null]);
        $summary = $reports->storage();
        self::assertSame(['originals' => 0, 'versions' => 10, 'trash' => 5],
            array_intersect_key($summary, array_flip(['originals', 'versions', 'trash'])));
    }

    public function test_security_reports_and_revocation_have_separate_permissions_and_write_an_audit_event(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $workspace = $this->workspace();
        $folder = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Reports'])->assertCreated()->json('id');
        $share = $this->postJson($this->url($workspace, 'shares'), ['title' => 'Client link', 'entryIds' => [$folder]])->assertCreated()->json();
        Gate::define('studio.administration.security', fn () => false);
        $this->getJson(self::API.'access?kind=links')->assertForbidden();
        Gate::define('studio.administration.security', fn () => true);
        $this->getJson(self::API.'access?kind=links')->assertOk()->assertJsonPath('items.0.id', $share['id'])
            ->assertJsonMissingPath('items.0.url')->assertJsonMissingPath('items.0.tokenHash');
        $revoke = self::API.'access/links/'.$share['id'].'/revoke';
        Gate::define('studio.administration.revoke', fn () => false);
        $this->postJson($revoke, ['reason' => 'Test revocation'])->assertForbidden();
        Gate::define('studio.administration.revoke', fn () => true);
        $this->postJson($revoke, ['reason' => 'Test revocation'])->assertOk();
        $this->postJson($revoke, ['reason' => 'Retry of the same request'])->assertOk();
        $this->getJson(self::API.'access?kind=links')->assertOk()->assertJsonPath('items', []);
        $this->getJson($share['url'])->assertNotFound();
        $this->assertSame(1, DB::table('fms_governance_audit')->where('operation', 'access.revoked')->count());
    }

    public function test_rendition_retry_requires_permission_and_reuses_the_original_processing_identity(): void
    {
        config()->set('media-studio.administration.enabled', true);
        Queue::fake();
        $workspace = $this->workspace();
        $this->withHeader('Idempotency-Key', 'administration-image-test')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->image('asset.png', 20, 20),
        ])->assertCreated();
        $job = DB::table('fms_renditions')->whereNotNull('recipe')->value('id');
        DB::table('fms_renditions')->where('id', $job)->update(['state' => 'failed', 'attempts' => 3]);
        $url = self::API.'jobs/renditions/'.$job.'/retry';
        Gate::define('studio.administration.processing', fn () => false);
        $this->postJson($url)->assertForbidden();
        Gate::define('studio.administration.processing', fn () => true);
        $this->postJson($url)->assertOk()->assertJsonPath('accepted', true);
        $this->postJson($url)->assertOk();
        $this->assertDatabaseHas('fms_renditions', ['id' => $job, 'attempts' => 0, 'state' => 'queued']);
        $this->assertSame(1, DB::table('fms_governance_audit')->where('operation', 'rendition.requeued')->count());
        $this->getJson(self::API.'jobs/renditions/'.$job)->assertOk()
            ->assertJsonPath('entryName', 'asset.png')->assertJsonPath('state', 'queued')->assertJsonCount(1, 'history');
    }

    public function test_operations_are_independent_and_filters_and_export_keep_their_scope(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $workspace = $this->workspace('Campaign 100%');
        $this->workspace('Campaign 1000');
        $this->getJson(self::API.'workspaces?search='.urlencode('Campaign 100%'))->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $workspace);
        $this->getJson(self::API.'capabilities')->assertOk()->assertJsonMissingPath('workspaces');
        $scope = DB::table('fms_workspaces')->where('public_id', $workspace)->first();
        app(GovernanceAudit::class)->record($scope, new Principal('user', 'operator'), 'access.revoked', 'links', 'fixture',
            ['reason' => 'Expired agreement', 'secret' => 'omit']);
        $event = DB::table('fms_governance_audit')->where('operation', 'access.revoked')->value('id');
        Gate::define('studio.administration.audit_export', fn () => false);
        $this->getJson(self::API.'activity/export?stream=governance')->assertForbidden();
        $this->getJson(self::API.'activity/events/'.$event)->assertForbidden();
        Gate::define('studio.administration.audit_export', fn () => true);
        $this->getJson(self::API.'activity/export?stream=governance&before='.now()->utc()->toDateString().'&operation=access.revoked')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('truncated', false)->assertJsonMissingPath('items.0.changes');
        $this->getJson(self::API.'activity/events/'.$event)->assertOk()
            ->assertJsonPath('changes.reason', 'Expired agreement')->assertJsonMissingPath('changes.secret');
    }

    public function test_workspace_upload_capacity_is_enforced_by_publication_and_limit_writes_are_audited(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $id = $this->workspace('Limited');
        $endpoint = self::API.'workspaces/'.$id.'/limits';
        Gate::define('studio.administration.capacity', fn () => false);
        $this->putJson($endpoint, ['limitMiB' => 1, 'warningPercent' => 80])->assertForbidden();
        Gate::define('studio.administration.capacity', fn () => true);
        $this->putJson($endpoint, ['limitMiB' => 1, 'warningPercent' => 80])->assertOk()->assertJsonPath('limitBytes', 1048576);
        $this->putJson($endpoint, ['limitMiB' => 1, 'warningPercent' => 80])->assertOk();
        $this->withHeader('Idempotency-Key', 'capacity-first-asset')->postJson($this->url($id, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('first.txt', str_repeat('a', 800000)),
        ])->assertCreated();
        $this->withHeader('Idempotency-Key', 'capacity-second-asset')->postJson($this->url($id, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('second.txt', str_repeat('a', 250000)),
        ])->assertUnprocessable();
        $this->assertSame(1, DB::table('fms_governance_audit')->where('operation', 'workspace.capacity_updated')->count());
        $this->getJson(self::API.'workspaces')->assertOk()->assertJsonPath('items.0.managedBytes', 800000)
            ->assertJsonPath('items.0.warningPercent', 80);
    }

    public function test_ai_limit_prevents_provider_call_and_reports_measured_usage(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $id = $this->workspace('Measured');
        config()->set('media-studio.administration.ai_limits', [$id => ['assistant' => 1]]);
        config()->set('media-studio.administration.ai_prices', ['provider' => ['model' => ['currency' => 'USD', 'input_per_million' => 2, 'output_per_million' => 10]]]);
        $workspace = DB::table('fms_workspaces')->where('public_id', $id)->first();
        $metrics = app(AiMetrics::class);
        $measurement = $metrics->begin($workspace, 'assistant', 'provider', 'model');
        $metrics->finish($measurement, true, ['input_tokens' => 1000, 'output_tokens' => 200]);
        $called = false;
        try {
            $metrics->measure($workspace, 'assistant', 'provider', 'model', function () use (&$called): void {
                $called = true;
            });
            $this->fail('The provider call should have been rejected.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(429, $error->getStatusCode());
        }
        $this->assertFalse($called);
        $this->getJson(self::API.'ai-usage?days=7&workspaceId='.$id)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.started', 1)->assertJsonPath('items.0.inputTokens', 1000)
            ->assertJsonPath('items.0.costEstimate.amount', 0.004);
    }

    public function test_rendition_batch_is_idempotent_and_progress_survives_advancing(): void
    {
        config()->set('media-studio.administration.enabled', true);
        Queue::fake();
        $id = $this->workspace('Campaign');
        $this->withHeader('Idempotency-Key', 'batch-preview-image')->postJson($this->url($id, 'uploads'), [
            'file' => UploadedFile::fake()->image('asset.png', 20, 20),
        ])->assertCreated();
        DB::table('fms_renditions')->whereNotNull('recipe')->update(['state' => 'ready']);
        $preview = $this->getJson(self::API.'jobs/batches/preview?workspaceId='.$id.'&limit=10')
            ->assertOk()->assertJsonPath('eligible', 1)->json();
        $input = ['workspaceId' => $id, 'limit' => 10, 'fingerprint' => $preview['fingerprint'], 'requestId' => (string) Str::uuid()];
        $batch = $this->postJson(self::API.'jobs/batches', $input)->assertOk()->assertJsonPath('state', 'running')->json('id');
        $this->postJson(self::API.'jobs/batches', $input)->assertOk()->assertJsonPath('id', $batch);
        app(RenditionBatches::class)->advance();
        $this->getJson(self::API.'jobs/batches')->assertOk()->assertJsonPath('0.processed', 1);
        DB::table('fms_renditions')->whereNotNull('recipe')->update(['state' => 'ready']);
        app(RenditionBatches::class)->advance();
        $this->getJson(self::API.'jobs/batches')->assertOk()->assertJsonPath('0.completed', 1)->assertJsonPath('0.state', 'complete');
        $this->assertSame(1, DB::table('fms_governance_audit')->where('operation', 'rendition.batch_started')->count());
    }

    public function test_storage_check_retains_progress_and_distinguishes_registered_bytes_from_listed_storage(): void
    {
        config()->set('media-studio.administration.enabled', true);
        $id = $this->workspace('Audited storage');
        $this->withHeader('Idempotency-Key', 'administration-storage-asset')->postJson($this->url($id, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('asset.txt', 'hello'),
        ])->assertCreated();
        $asset = DB::table('fms_asset_versions')->first(['disk', 'object_key']);
        Storage::disk($asset->disk)->delete($asset->object_key);
        Gate::define('studio.administration.storage', fn () => false);
        $this->postJson(self::API.'storage/checks', ['workspaceId' => $id])->assertForbidden();
        Gate::define('studio.administration.storage', fn () => true);
        $this->postJson(self::API.'storage/checks', ['workspaceId' => $id])->assertOk()->assertJsonPath('accepted', true);
        $check = app(StorageCheck::class);
        $check->scheduled();
        $check->scheduled();
        $this->getJson(self::API.'reports/storage')->assertOk()->assertJsonPath('originals', 5)
            ->assertJsonPath('checks.0.phase', 'complete')->assertJsonPath('checks.0.missing', 1)
            ->assertJsonPath('checks.0.listedBytes', null);
    }

    public function test_storage_check_rechecks_missing_objects_by_the_exact_scanned_key(): void
    {
        $workspace = $this->workspace('Storage race');
        foreach (['changed', 'missing'] as $name) {
            $this->withHeader('Idempotency-Key', 'storage-race-'.$name)->postJson($this->url($workspace, 'uploads'), [
                'file' => UploadedFile::fake()->createWithContent($name.'.txt', 'fixture'),
            ])->assertCreated();
        }
        $versions = DB::table('fms_asset_versions')->orderBy('id')->get(['id', 'disk', 'object_key']);
        [$changed, $missing] = $versions->all();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('fileExists')->once()->with($changed->object_key)->andReturnUsing(function () use ($changed): bool {
            DB::table('fms_asset_versions')->where('id', $changed->id)->update(['object_key' => $changed->object_key.'-replacement']);

            return false;
        });
        $disk->shouldReceive('fileExists')->once()->with($missing->object_key)->andReturn(false);
        Storage::shouldReceive('disk')->with($changed->disk)->andReturn($disk);

        app(StorageCheck::class)->advance($workspace);

        $state = json_decode(DB::table('fms_admin_storage_checks')->value('progress'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $state['checked']);
        $this->assertSame(1, $state['missing']);
        $this->assertSame(0, $state['unableToVerify']);
    }
}
