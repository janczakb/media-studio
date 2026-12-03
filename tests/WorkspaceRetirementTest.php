<?php

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Workspaces\WorkspaceRetirement;

final class WorkspaceRetirementTest extends TestCase
{
    public function test_move_preserves_identity_bytes_and_hierarchy_then_removes_source(): void
    {
        $source = $this->workspace('Source');
        $target = $this->workspace('Destination');
        $folder = $this->postJson($this->url($source, 'folders'), ['name' => 'Nested'])->assertCreated()->json('id');
        $file = $this->withHeader('Idempotency-Key', (string) Str::ulid())->postJson($this->url($source, 'uploads'), ['parent' => $folder, 'file' => UploadedFile::fake()->image('sample.png', 20, 20)])->assertCreated()->json('id');
        $entry = DB::table('fms_entries')->where('public_id', $file)->first();
        $version = DB::table('fms_asset_versions')->where('id', $entry->current_version_id)->first();
        $bytes = Storage::disk($version->disk)->get($version->object_key);
        $targetId = DB::table('fms_workspaces')->where('public_id', $target)->value('id');
        $tag = DB::table('fms_tags')->insertGetId(['public_id' => (string) Str::ulid(), 'workspace_id' => $entry->workspace_id, 'locale' => 'en', 'name' => 'Keep tag', 'normalized_name' => 'keep tag']);
        DB::table('fms_entry_tags')->insert(['entry_id' => $entry->id, 'tag_id' => $tag]);
        $comment = (string) Str::ulid();
        DB::table('fms_comments')->insert(['public_id' => $comment, 'workspace_id' => $entry->workspace_id, 'entry_id' => $entry->id, 'author_key' => str_repeat('a', 64), 'author_type' => 'user', 'author_id' => 'member-uuid-001', 'body' => 'Preserve comment', 'mentions' => '[]', 'request_key' => str_repeat('c', 64), 'created_at' => now(), 'updated_at' => now()]);
        $share = $this->postJson($this->url($source, 'shares'), ['title' => 'Published', 'entryIds' => [$file], 'visibility' => 'publish'])->assertCreated()->json();
        $op = $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Source', 'mode' => 'move', 'target' => $target])->assertAccepted()->json('id');
        $this->postJson($this->url($source, 'folders'), ['name' => 'Blocked'])->assertStatus(423);
        $this->getJson($share['url'])->assertNotFound();
        $this->finish($op);
        $new = DB::table('fms_asset_versions')->where('id', $version->id)->first();
        $this->assertNotSame($version->object_key, $new->object_key);
        $this->assertSame($bytes, Storage::disk($new->disk)->get($new->object_key));
        Storage::disk($version->disk)->assertMissing($version->object_key);
        $this->assertDatabaseMissing('fms_workspaces', ['public_id' => $source]);
        $this->assertDatabaseHas('fms_comments', ['public_id' => $comment, 'workspace_id' => $targetId, 'body' => 'Preserve comment']);
        $this->assertSame('Keep tag', DB::table('fms_entry_tags as et')->join('fms_tags as t', 't.id', '=', 'et.tag_id')->where('et.entry_id', $entry->id)->where('t.workspace_id', $targetId)->value('t.name'));
        $this->getJson($this->url($target, 'entries/'.$file))->assertOk()->assertJsonPath('id', $file);
        $this->assertDatabaseHas('fms_entries', ['id' => $entry->id, 'current_version_id' => $entry->current_version_id]);
    }

    public function test_delete_removes_owned_objects_and_shares_but_rejects_wrong_confirmation_and_target(): void
    {
        $source = $this->workspace('Remove');
        $file = $this->withHeader('Idempotency-Key', (string) Str::ulid())->postJson($this->url($source, 'uploads'), ['file' => UploadedFile::fake()->image('delete.png')])->assertCreated()->json('id');
        $version = DB::table('fms_asset_versions')->whereIn('entry_id', DB::table('fms_entries')->select('id')->where('public_id', $file))->first();
        $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Wrong', 'mode' => 'delete'])->assertUnprocessable();
        $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Remove', 'mode' => 'move', 'target' => $source])->assertUnprocessable();
        $op = $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Remove', 'mode' => 'delete'])->assertAccepted()->json('id');
        $this->finish($op);
        Storage::disk($version->disk)->assertMissing($version->object_key);
        $this->assertDatabaseMissing('fms_entries', ['public_id' => $file]);
    }

    public function test_retirement_refuses_to_delete_a_workspace_that_still_has_application_references(): void
    {
        $workspace = $this->workspace('Referenced');
        $file = $this->withHeader('Idempotency-Key', (string) Str::ulid())->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->image('referenced.png'),
        ])->assertCreated()->json('id');
        $entry = DB::table('fms_entries')->where('public_id', $file)->first();
        $usage = DB::table('fms_usages')->insertGetId([
            'workspace_id' => $entry->workspace_id, 'entry_id' => $entry->id, 'owner_key' => str_repeat('a', 64),
            'owner_type' => 'record', 'owner_id' => '12', 'attribute' => 'body', 'slot' => 'image',
        ]);

        $this->postJson($this->url($workspace, 'retirement'), ['confirmName' => 'Referenced', 'mode' => 'delete'])->assertConflict();
        $this->assertDatabaseHas('fms_workspaces', ['id' => $entry->workspace_id, 'retirement_id' => null]);
        $this->assertDatabaseHas('fms_usages', ['id' => $usage]);
        $this->getJson($this->url($workspace, 'entries/'.$file))->assertOk();
    }

    public function test_move_keeps_the_source_record_when_the_copied_bytes_fail_verification(): void
    {
        $source = $this->workspace('Source');
        $target = $this->workspace('Destination');
        $file = $this->withHeader('Idempotency-Key', (string) Str::ulid())->postJson($this->url($source, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('original.txt', 'original'),
        ])->assertCreated()->json('id');
        $entry = DB::table('fms_entries')->where('public_id', $file)->first();
        $version = DB::table('fms_asset_versions')->where('id', $entry->current_version_id)->first();
        $disk = Storage::disk($version->disk);
        $disk->put($version->object_key, 'modified');
        $operation = $this->postJson($this->url($source, 'retirement'), [
            'confirmName' => 'Source', 'mode' => 'move', 'target' => $target,
        ])->assertAccepted()->json('id');

        app(WorkspaceRetirement::class)->step($operation);
        $this->assertDatabaseHas('fms_workspace_operations', ['id' => $operation, 'state' => 'failed']);
        $this->assertDatabaseHas('fms_workspace_objects', ['operation' => $operation, 'source_id' => $version->id, 'copied_at' => null]);
        $this->assertDatabaseHas('fms_asset_versions', ['id' => $version->id, 'object_key' => $version->object_key]);
        $this->assertDatabaseHas('fms_entries', ['id' => $entry->id, 'workspace_id' => $entry->workspace_id]);

        $disk->put($version->object_key, 'original');
        $this->postJson('/media-studio/api/v1/workspace-operations/'.$operation.'/retry')->assertOk();
        $this->finish($operation);
        $targetKey = DB::table('fms_asset_versions')->where('id', $version->id)->value('object_key');
        $this->assertSame('original', $disk->get($targetKey));
    }

    public function test_replaying_admission_returns_saved_operation_and_rejects_another_mode(): void
    {
        $source = $this->workspace('Remove');
        $target = $this->workspace('Destination');
        $url = $this->url($source, 'retirement');
        $request = ['confirmName' => 'Remove', 'mode' => 'delete'];
        $id = $this->postJson($url, $request)->assertAccepted()->json('id');
        $this->postJson($url, $request)->assertAccepted()->assertJsonPath('id', $id);
        $this->postJson($url, ['confirmName' => 'Remove', 'mode' => 'move', 'target' => $target])->assertConflict();
        $this->assertDatabaseCount('fms_workspace_operations', 1);
    }

    public function test_worker_stops_on_revoked_ownership_and_can_resume_after_owner_reauthorization(): void
    {
        $source = $this->workspace('Paused');
        $op = $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Paused', 'mode' => 'delete'])->assertAccepted()->json('id');
        $wid = DB::table('fms_workspaces')->where('public_id', $source)->value('id');
        DB::table('fms_memberships')->where('workspace_id', $wid)->update(['role' => 'viewer']);
        app(WorkspaceRetirement::class)->step($op);
        $this->assertDatabaseHas('fms_workspace_operations', ['id' => $op, 'state' => 'failed']);
        $this->assertDatabaseHas('fms_workspaces', ['id' => $wid]);
        DB::table('fms_memberships')->where('workspace_id', $wid)->update(['role' => 'owner']);
        $this->postJson('/media-studio/api/v1/workspace-operations/'.$op.'/retry')->assertOk();
        $this->finish($op);
    }

    public function test_maintenance_dispatches_ready_work_after_a_queue_failure_even_with_a_full_batch_of_ineligible_rows(): void
    {
        $this->freezeTime();
        config(['media-studio.workspaces.operations.connection' => 'database']);
        $source = $this->workspace('Remove');
        $dispatch = $this->mock(Dispatcher::class);
        $dispatch->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));

        $id = $this->postJson($this->url($source, 'retirement'), ['confirmName' => 'Remove', 'mode' => 'delete'])
            ->assertAccepted()->json('id');
        $row = (array) DB::table('fms_workspace_operations')->where('id', $id)->first();
        $this->assertSame(now()->toDateTimeString(), $row['dispatched_at']);

        $blocked = [];
        for ($i = 0; $i < 11; $i++) {
            $blocked[] = array_replace($row, [
                'id' => (string) Str::ulid(),
                'updated_at' => now()->subMinutes(10),
                'dispatched_at' => $i < 10 ? now()->addMinute() : null,
                'lease_until' => $i === 10 ? now()->addMinutes(10) : null,
            ]);
        }
        DB::table('fms_workspace_operations')->insert($blocked);

        $this->artisan('media-studio:workspaces:maintain')->assertSuccessful();
        $this->travel(5)->minutes();
        $dispatch->shouldReceive('dispatch')->once()->andReturnNull();
        $this->artisan('media-studio:workspaces:maintain')->assertSuccessful();

        $this->assertDatabaseHas('fms_workspace_operations', ['id' => $id, 'dispatched_at' => now()]);
        $this->assertDatabaseHas('fms_workspace_operations', ['id' => $blocked[10]['id'], 'dispatched_at' => null]);
    }

    public function test_workspace_removal_selects_a_leaf_batch_in_one_query(): void
    {
        $workspace = $this->workspace('Batch');
        for ($index = 0; $index < 7; $index++) {
            $this->postJson($this->url($workspace, 'folders'), ['name' => 'Folder '.$index])->assertCreated();
        }
        $operation = $this->postJson($this->url($workspace, 'retirement'), ['confirmName' => 'Batch', 'mode' => 'delete'])
            ->assertAccepted()->json('id');
        DB::enableQueryLog();
        try {
            app(WorkspaceRetirement::class)->step($operation);
            $selections = collect(DB::getQueryLog())->where(fn (array $query): bool => str_contains($query['query'], 'as "e"')
                && str_contains($query['query'], 'not exists') && str_contains($query['query'], 'order by "e"."id" desc'))->count();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame(1, $selections);
        $this->assertDatabaseHas('fms_workspace_operations', ['id' => $operation, 'processed' => 5]);
        $this->finish($operation);
    }

    private function finish(string $id): void
    {
        for ($i = 0; $i < 30; $i++) {
            app(WorkspaceRetirement::class)->step($id);
            $row = DB::table('fms_workspace_operations')->where('id', $id)->first();
            $this->assertNotSame('failed', $row->state, $row->error ?? '');
            if ($row->state === 'completed') {
                return;
            }
        }
        $this->fail('Retirement did not complete in bounded fixture steps.');
    }
}
