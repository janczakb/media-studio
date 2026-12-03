<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class AssetRightsTest extends TestCase
{
    public function test_expiry_denies_existing_embed_share_and_new_publication_but_preserves_bytes(): void
    {
        $workspace = $this->workspace();
        $file = $this->upload($workspace);
        $entry = $this->url($workspace, 'entries/'.$file['id']);
        $embed = $entry.'/versions/'.$file['versionId'].'/content';
        $this->get($embed)->assertOk();
        $share = $this->postJson($this->url($workspace, 'shares'), ['title' => 'Public', 'entryIds' => [$file['id']], 'allowDownload' => true])->assertCreated()->json('url');

        $policy = ['license' => 'Campaign 2026', 'expiresAt' => now()->addHour()->toIso8601String(), 'legalHold' => false, 'revision' => $file['revision']];
        $this->putJson($entry.'/rights', $policy)->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('license', 'Campaign 2026');
        $this->putJson($entry.'/rights', $policy)->assertConflict();
        $this->get($share.'/entries/'.$file['id'].'/download')->assertOk();

        $this->travel(61)->minutes();
        $this->get($embed)->assertForbidden();
        $this->head($embed)->assertForbidden();
        $this->withHeader('Idempotency-Key', 'expired-license-copy')->postJson($entry.'/duplicate-file', [
            'name' => 'Expired copy.png', 'revision' => 2,
        ])->assertForbidden();
        $this->assertDatabaseCount('fms_entries', 1);
        $this->get($share.'/entries/'.$file['id'].'/preview')->assertForbidden();
        $this->get($share.'/entries/'.$file['id'].'/download')->assertForbidden();
        $this->postJson($this->url($workspace, 'shares'), ['title' => 'Public', 'entryIds' => [$file['id']], 'visibility' => 'publish'])->assertForbidden();
        $this->getJson($entry.'/rights')->assertOk()->assertJsonPath('license', 'Campaign 2026');
        self::assertNotEmpty(Storage::disk('studio-test')->allFiles());
    }

    public function test_legal_hold_blocks_file_folder_and_workspace_deletion(): void
    {
        $workspace = $this->workspace('Held workspace');
        $folder = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Nested'])->assertCreated()->json();
        $file = $this->upload($workspace, $folder['id']);
        $entry = $this->url($workspace, 'entries/'.$file['id']);
        $this->putJson($entry.'/rights', ['license' => null, 'expiresAt' => null, 'legalHold' => true, 'revision' => $file['revision']])->assertOk();
        $this->postJson($entry.'/trash', ['revision' => 2])->assertConflict();
        $tree = $this->postJson($this->url($workspace, 'entries/'.$folder['id'].'/trash'), [
            'revision' => $folder['revision'], 'requestId' => (string) Str::uuid(),
        ])->assertAccepted()->json('treeOperation.id');
        $operation = $this->url($workspace, 'tree-operations/'.$tree.'/advance');
        for ($index = 0; $index < 10; $index++) {
            $state = $this->postJson($operation)->assertOk()->json('treeOperation.state');
            if ($state !== 'preparing') {
                break;
            }
        }
        self::assertSame('failed', $state);

        $this->postJson($this->url($workspace, 'retirement'), ['mode' => 'delete', 'confirmName' => 'Held workspace'])->assertConflict();
        $this->getJson($this->url($workspace, 'audit').'?operation=asset.rights_changed')
            ->assertOk()->assertJsonPath('items.0.changes.legalHold', true);
        $this->getJson($this->url($this->workspace('Other'), 'entries/'.$file['id'].'/rights'))->assertNotFound();
        $this->putJson($entry.'/rights', ['license' => null, 'expiresAt' => null, 'legalHold' => false, 'revision' => 2])->assertOk();
        $this->postJson($entry.'/trash', ['revision' => 3])->assertOk();
    }

    public function test_expiry_blocks_streaming_and_prepared_archives_containing_the_file(): void
    {
        config([
            'media-studio.downloads.background_enabled' => true,
            'media-studio.downloads.background_disk' => 'studio-test',
            'queue.default' => 'sync',
        ]);
        $workspace = $this->workspace();
        $file = $this->upload($workspace);
        $entry = $this->url($workspace, 'entries/'.$file['id']);
        $this->putJson($entry.'/rights', [
            'license' => 'One hour', 'expiresAt' => now()->addHour()->toIso8601String(), 'legalHold' => false, 'revision' => $file['revision'],
        ])->assertOk();
        $share = $this->postJson($this->url($workspace, 'shares'), [
            'title' => 'Delivery', 'entryIds' => [$file['id']], 'allowDownload' => true, 'allowArchive' => true,
        ])->assertCreated()->json('url');
        $id = $this->postJson($share.'/archive-jobs')->assertAccepted()->json('id');
        $result = $share.'/archive-jobs/'.$id.'/result';
        $this->get($result)->assertDownload('shared-collection.zip');

        $this->travel(61)->minutes();
        $this->get($share.'/download')->assertForbidden();
        $this->get($result)->assertForbidden();
    }

    private function upload(string $workspace, ?string $folder = null): array
    {
        return $this->withHeader('Idempotency-Key', 'studio-legal-policy-test')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->image('licensed.png'), 'parent' => $folder,
        ])->assertCreated()->json();
    }
}
