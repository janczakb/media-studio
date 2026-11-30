<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use UseFlex\MediaCore\Encryption\EncryptionFailure;

final class EncryptedWorkspaceRecoveryTest extends TestCase
{
    public function test_restored_database_private_objects_and_keys_can_serve_the_same_version(): void
    {
        $root = sys_get_temp_dir().'/fms-recovery-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($root.'/source');
        File::ensureDirectoryExists($root.'/restored');
        $key = 'base64:'.base64_encode(random_bytes(32));
        config([
            'media-studio.storage.disk' => 'recovery-encrypted',
            'media-studio.encryption.mode' => 'application',
            'media-studio.encryption.experimental_file_driver' => true,
            'media-studio.encryption.active_key' => 'snapshot-key',
            'media-studio.encryption.keys' => ['snapshot-key' => $key],
            'filesystems.disks.recovery-backing' => ['driver' => 'local', 'root' => $root.'/source', 'throw' => true],
            'filesystems.disks.recovery-encrypted' => [
                'driver' => 'fms-encrypted', 'backing_disk' => 'recovery-backing', 'scope' => 'recovery-drill', 'throw' => true,
            ],
        ]);

        try {
            $workspace = $this->workspace();
            $plain = str_repeat('A private production backup needs an encryption key. ', 900);
            $entry = $this->withHeader('Idempotency-Key', 'encrypted-recovery-drill')->postJson($this->url($workspace, 'uploads'), [
                'file' => UploadedFile::fake()->createWithContent('backup.txt', $plain),
            ])->assertCreated()->json();
            $version = DB::table('fms_asset_versions')->where('id', $entry['versionId'])->first();
            $content = $this->url($workspace, 'entries/'.$entry['id'].'/versions/'.$entry['versionId'].'/content');
            $this->get($content)->assertOk()->assertStreamedContent($plain);
            $ciphertext = Storage::disk('recovery-backing')->get($version->object_key);
            self::assertStringStartsWith('FMSENC01', $ciphertext);

            DB::statement('VACUUM INTO ?', [$root.'/snapshot.sqlite']);
            self::assertTrue(File::copyDirectory($root.'/source', $root.'/restored'));
            config([
                'database.connections.testing.database' => $root.'/snapshot.sqlite',
                'filesystems.disks.recovery-backing.root' => $root.'/restored',
                'media-studio.encryption.active_key' => 'wrong-key',
                'media-studio.encryption.keys' => ['wrong-key' => 'base64:'.base64_encode(random_bytes(32))],
            ]);
            DB::purge('testing');
            Storage::forgetDisk(['recovery-encrypted', 'recovery-backing']);
            $this->assertDatabaseHas('fms_asset_versions', ['id' => $version->id, 'sha256' => hash('sha256', $plain)]);
            try {
                Storage::disk('recovery-encrypted')->readStream($version->object_key);
                self::fail('Restoring database and storage without the corresponding key must fail.');
            } catch (EncryptionFailure) {
                self::assertTrue(true);
            }

            config([
                'media-studio.encryption.active_key' => 'snapshot-key',
                'media-studio.encryption.keys' => ['snapshot-key' => $key],
            ]);
            Storage::forgetDisk('recovery-encrypted');
            $this->get($content)->assertOk()->assertStreamedContent($plain);
        } finally {
            DB::purge('testing');
            Storage::forgetDisk(['recovery-encrypted', 'recovery-backing']);
            File::deleteDirectory($root);
        }
    }
}
