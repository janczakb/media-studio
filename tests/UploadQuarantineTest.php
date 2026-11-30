<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use UseFlex\MediaStudio\Uploads\UploadScanner;

final class UploadQuarantineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('media-studio.upload.quarantine.scanner', QuarantineTestScanner::class);
        $this->app->singleton(QuarantineTestScanner::class);
    }

    public function test_only_a_clean_staged_original_becomes_visible_and_a_replay_does_not_rescan(): void
    {
        $workspace = $this->workspace();
        $scanner = app(QuarantineTestScanner::class);
        $scanner->check = function (string $bytes): bool {
            self::assertSame('Verified upload bytes', $bytes);
            $this->assertDatabaseCount('fms_asset_versions', 0);
            $this->assertDatabaseCount('fms_entries', 0);

            return true;
        };

        $this->upload($workspace)->assertCreated();
        $this->assertDatabaseCount('fms_asset_versions', 1);
        $this->upload($workspace)->assertCreated();
        self::assertSame(1, $scanner->calls);
    }

    public function test_detection_cleans_staged_bytes_and_never_publishes_the_entry(): void
    {
        $workspace = $this->workspace();
        app(QuarantineTestScanner::class)->check = static fn () => false;

        $this->upload($workspace)->assertUnprocessable();
        $this->assertDatabaseCount('fms_asset_versions', 0);
        $this->assertDatabaseCount('fms_entries', 0);
        self::assertSame([], Storage::disk('studio-test')->allFiles());
    }

    public function test_scanner_outage_is_retryable_without_publishing_or_reserving_a_name(): void
    {
        Exceptions::fake();
        $workspace = $this->workspace();
        $scanner = app(QuarantineTestScanner::class);
        $scanner->check = static fn () => throw new RuntimeException('Test scanner outage.');

        $this->upload($workspace)->assertServiceUnavailable();
        $this->assertDatabaseCount('fms_asset_versions', 0);
        self::assertSame([], Storage::disk('studio-test')->allFiles());

        $scanner->check = static fn () => true;
        $this->upload($workspace)->assertCreated();
        $this->assertDatabaseCount('fms_asset_versions', 1);
    }

    public function test_guest_rejection_does_not_consume_the_share_quota(): void
    {
        config()->set('media-studio.sharing.guest_upload_enabled', true);
        $workspace = $this->workspace();
        $folder = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Guest uploads'])->assertCreated()->json('id');
        $share = $this->postJson($this->url($workspace, 'shares'), ['title' => 'Upload', 'entryIds' => [$folder], 'allowUpload' => true])->assertCreated()->json();
        app(QuarantineTestScanner::class)->check = static fn () => false;

        $this->withHeader('Idempotency-Key', 'quarantine-guest-upload')->postJson($share['url'].'/uploads', [
            'file' => UploadedFile::fake()->createWithContent('submission.txt', 'Guest submission'),
        ])->assertUnprocessable();

        $this->assertDatabaseHas('fms_shares', ['public_id' => $share['id'], 'guest_upload_count' => 0]);
        $this->assertDatabaseCount('fms_asset_versions', 0);
    }

    public function test_resumable_upload_remains_private_until_the_final_scan_passes(): void
    {
        $staging = sys_get_temp_dir().'/fms-quarantine-'.bin2hex(random_bytes(12));
        config()->set('media-studio.upload.sessions.enabled', true);
        config()->set('media-studio.upload.sessions.staging_directory', $staging);
        $workspace = $this->workspace();
        $bytes = 'Chunked upload bytes';
        $scanner = app(QuarantineTestScanner::class);
        $scanner->check = static fn () => false;

        try {
            $session = $this->postJson($this->url($workspace, 'upload-sessions'), [
                'name' => 'chunked.txt', 'size' => strlen($bytes), 'key' => 'quarantine-chunk-session',
            ])->assertCreated()->json('id');
            $endpoint = $this->url($workspace, 'upload-sessions/'.$session);
            $this->call('PUT', $endpoint.'/parts/0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $bytes)
                ->assertSuccessful();
            $this->postJson($endpoint.'/complete')->assertUnprocessable();
            $this->assertDatabaseCount('fms_asset_versions', 0);
            self::assertSame([], Storage::disk('studio-test')->allFiles());

            $scanner->check = static fn (string $content) => $content === $bytes;
            $this->postJson($endpoint.'/complete')->assertSuccessful();
            $this->assertDatabaseCount('fms_asset_versions', 1);
        } finally {
            File::deleteDirectory($staging);
        }
    }

    private function upload(string $workspace)
    {
        return $this->withHeader('Idempotency-Key', 'quarantine-ordinary-upload')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('test.txt', 'Verified upload bytes'),
        ]);
    }
}

final class QuarantineTestScanner implements UploadScanner
{
    public \Closure $check;

    public int $calls = 0;

    public function isClean($stream, int $size, string $sha256): bool
    {
        $this->calls++;
        $bytes = stream_get_contents($stream);
        if ($bytes === false || strlen($bytes) !== $size || ! hash_equals($sha256, hash('sha256', $bytes))) {
            throw new RuntimeException('The staged content differs from the tested upload.');
        }

        return ($this->check)($bytes);
    }
}
