<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use UseFlex\MediaStudio\DocumentThumbnails\DocumentThumbnails;
use UseFlex\MediaStudio\DocumentThumbnails\OfficeThumbnailGenerator;
use UseFlex\MediaStudio\DocumentThumbnails\PdfThumbnailGenerator;
use UseFlex\MediaStudio\DocumentThumbnails\TextThumbnailGenerator;
use UseFlex\MediaStudio\DocumentThumbnails\ThumbnailGenerator;
use UseFlex\MediaStudio\DocumentThumbnails\VipsPdfThumbnailGenerator;
use UseFlex\MediaStudio\Processing\GenerateThumbnail;

final class DocumentThumbnailsTest extends TestCase
{
    private function uploadDocument(string $workspace, string $filename = 'document.pdf'): array
    {
        return $this->withHeader('Idempotency-Key', 'document-test-'.bin2hex(random_bytes(12)))->postJson($this->url($workspace, 'uploads'), ['file' => UploadedFile::fake()->createWithContent($filename, file_get_contents(__DIR__.'/fixtures/documents/portrait.pdf'))])->assertCreated()->json();
    }

    public function test_disabled_does_not_admit_document_work(): void
    {
        Bus::fake([GenerateThumbnail::class]);
        $this->uploadDocument($this->workspace());
        self::assertSame(0, DB::table('fms_renditions')->count());
        Bus::assertNotDispatched(GenerateThumbnail::class);
    }

    public function test_command_mode_generates_only_a_thumbnail_and_preserves_original(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.formats.application/pdf.generator', FixtureDocumentGenerator::class);
        Bus::fake([GenerateThumbnail::class]);
        $w = $this->workspace();
        $file = $this->uploadDocument($w);
        Bus::assertNotDispatched(GenerateThumbnail::class);
        self::assertSame(1, DB::table('fms_renditions')->count());
        $version = DB::table('fms_asset_versions')->first();
        $before = Storage::disk($version->disk)->get($version->object_key);
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true])->assertSuccessful();
        $row = DB::table('fms_renditions')->first();
        self::assertSame('ready', $row->state);
        self::assertSame('image/webp', $row->mime_type);
        self::assertSame([240, 480], [(int) $row->width, (int) $row->height]);
        self::assertSame($before, Storage::disk($version->disk)->get($version->object_key));
        $this->getJson($this->url($w, 'entries/'.$file['id']))->assertOk()->assertJsonPath('thumbnailState', 'ready')->assertJsonPath('previewUrl', null);
    }

    public function test_queue_sync_never_runs_a_document_conversion_inside_upload(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.execution', 'queue');
        config()->set('media-studio.processing.document_thumbnails.connection', 'sync');
        Bus::fake([GenerateThumbnail::class]);
        $this->uploadDocument($this->workspace());
        Bus::assertNotDispatched(GenerateThumbnail::class);
        self::assertSame('queued', DB::table('fms_renditions')->value('state'));
    }

    public function test_explicit_inline_pdf_runs_without_a_worker_and_avoids_dispatching_a_job(): void
    {
        config()->set([
            'media-studio.processing.document_thumbnails.enabled' => true,
            'media-studio.processing.document_thumbnails.execution' => 'inline',
            'media-studio.processing.document_thumbnails.formats.application/pdf.allow_inline' => true,
            'media-studio.processing.document_thumbnails.formats.application/pdf.generator' => FixtureDocumentGenerator::class,
        ]);
        Bus::fake([GenerateThumbnail::class]);
        $workspace = $this->workspace();
        $file = $this->uploadDocument($workspace);

        $this->getJson($this->url($workspace, 'entries/'.$file['id']))->assertJsonPath('thumbnailState', 'ready');
        Bus::assertNotDispatched(GenerateThumbnail::class);
    }

    public function test_queue_worker_leaves_a_command_recipe_for_the_same_version_to_artisan(): void
    {
        Bus::fake([GenerateThumbnail::class]);
        $workspace = $this->workspace();
        $file = $this->withHeader('Idempotency-Key', 'mixed-rendition-routes')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->image('photo.png', 100, 50),
        ])->assertCreated()->json();

        config()->set([
            'media-studio.processing.document_thumbnails.enabled' => true,
            'media-studio.processing.document_thumbnails.formats.image/png' => [
                'enabled' => true, 'execution' => 'command', 'generator' => FixtureDocumentGenerator::class,
            ],
            'media-studio.processing.thumbnails.preset' => 'standalone-document',
        ]);
        $processor = app(\UseFlex\MediaStudio\Processing\ThumbnailProcessor::class);
        $library = DB::table('fms_workspaces')->where('public_id', $workspace)->sole();
        $entry = DB::table('fms_entries')->where('public_id', $file['id'])->sole();
        $processor->schedule($library, $entry, \UseFlex\MediaStudio\Identity\Principal::fromUser(auth()->user()));
        Bus::assertDispatchedTimes(GenerateThumbnail::class, 1);

        Bus::dispatched(GenerateThumbnail::class)->sole()->handle($processor);
        $this->assertDatabaseHas('fms_renditions', ['preset' => 'preview-v1', 'state' => 'ready']);
        $this->assertDatabaseHas('fms_renditions', ['preset' => 'standalone-document', 'state' => 'queued', 'attempts' => 0]);

        $this->artisan('media-studio:renditions:reconcile', ['--run' => true])->assertSuccessful();
        $this->assertDatabaseHas('fms_renditions', ['preset' => 'standalone-document', 'state' => 'ready']);
    }

    public function test_a_failed_document_recipe_does_not_break_another_recipe_for_the_same_pdf(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.formats.application/pdf.generator', FailingDocumentRendererFixture::class);
        $workspace = $this->workspace();
        $file = $this->uploadDocument($workspace);

        config()->set('media-studio.processing.thumbnails.preset', 'alternate-page');
        config()->set('media-studio.processing.document_thumbnails.formats.application/pdf.generator', FixtureDocumentGenerator::class);
        $library = DB::table('fms_workspaces')->where('public_id', $workspace)->sole();
        $entry = DB::table('fms_entries')->where('public_id', $file['id'])->sole();
        app(\UseFlex\MediaStudio\Processing\ThumbnailProcessor::class)->schedule(
            $library, $entry, \UseFlex\MediaStudio\Identity\Principal::fromUser(auth()->user()),
        );

        $this->artisan('media-studio:renditions:reconcile', ['--run' => true])->assertFailed();
        $this->assertDatabaseHas('fms_renditions', ['preset' => 'thumbnail-v1', 'state' => 'failed', 'failure_code' => 'document_render_failed']);
        $this->assertDatabaseHas('fms_renditions', ['preset' => 'alternate-page', 'state' => 'ready']);
    }

    public function test_reconciliation_separates_command_documents_from_queue_work_and_continues_after_failure(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.formats.application/pdf.generator', FixtureDocumentGenerator::class);
        Bus::fake([GenerateThumbnail::class]);
        $workspace = $this->workspace();
        $corrupt = $this->uploadDocument($workspace);
        $healthy = $this->uploadDocument($workspace, 'healthy.pdf');
        $image = $this->withHeader('Idempotency-Key', 'document-reconcile-image')->postJson(
            $this->url($workspace, 'uploads'), ['file' => UploadedFile::fake()->image('photo.png')],
        )->assertCreated()->json();

        DB::table('fms_renditions')->where('version_id', $image['versionId'])->update(['last_dispatched_at' => null]);
        $this->artisan('media-studio:renditions:reconcile', ['--limit' => 1])->assertSuccessful();
        Bus::assertDispatchedTimes(GenerateThumbnail::class, 2);

        $version = DB::table('fms_asset_versions')->where('id', $corrupt['versionId'])->first();
        Storage::disk($version->disk)->put($version->object_key, 'changed bytes');
        DB::table('fms_renditions')->where('version_id', $healthy['versionId'])->update([
            'dispatch_attempts' => 12, 'last_dispatched_at' => now(),
        ]);
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true, '--limit' => 2])->assertFailed();

        $this->assertDatabaseHas('fms_renditions', ['version_id' => $corrupt['versionId'], 'state' => 'failed', 'failure_code' => 'source_changed']);
        $this->getJson($this->url($workspace, 'entries/'.$healthy['id']))->assertOk()->assertJsonPath('thumbnailState', 'ready');
    }

    public function test_real_pdf_generates_a_bounded_first_page_raster(): void
    {
        $binary = (new ExecutableFinder)->find('pdftoppm');
        if ($binary === null) {
            $this->markTestSkipped('Poppler is not installed.');
        }
        config()->set('media-studio.processing.document_thumbnails.pdf_binary', $binary);
        $stream = app(PdfThumbnailGenerator::class)->rasterize(__DIR__.'/fixtures/documents/portrait.pdf', ['width' => 480, 'timeout' => 10, 'max_raster_bytes' => 8388608]);
        try {
            $info = getimagesizefromstring(stream_get_contents($stream));
            self::assertSame([240, 480], array_slice($info, 0, 2));
        } finally {
            fclose($stream);
        }
    }

    public function test_pdf_thumbnail_follows_the_visible_crop_box(): void
    {
        $binary = (new ExecutableFinder)->find('pdftoppm');
        if ($binary === null) {
            $this->markTestSkipped('Poppler is not installed.');
        }
        config()->set('media-studio.processing.document_thumbnails.pdf_binary', $binary);
        $source = file_get_contents(__DIR__.'/fixtures/documents/portrait.pdf')."\n";
        $pageOffset = strlen($source);
        $source .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 600] /CropBox [0 400 300 550] /Contents 5 0 R /Resources << /Font << /F1 4 0 R >> >> >>\nendobj\n";
        $xref = strlen($source);
        $previousXref = strpos($source, "xref\n");
        $source .= "xref\n3 1\n".sprintf("%010d 00000 n \n", $pageOffset)
            ."trailer\n<< /Size 6 /Root 1 0 R /Prev ".$previousXref." >>\nstartxref\n".$xref."\n%%EOF\n";
        $file = tmpfile();
        fwrite($file, $source);
        try {
            $thumbnail = app(PdfThumbnailGenerator::class)->rasterize(stream_get_meta_data($file)['uri'], [
                'width' => 480, 'timeout' => 10, 'max_raster_bytes' => 8388608,
            ]);
            try {
                self::assertSame([480, 240], array_slice(getimagesizefromstring(stream_get_contents($thumbnail)), 0, 2));
            } finally {
                fclose($thumbnail);
            }
        } finally {
            fclose($file);
        }
    }

    public function test_vips_backend_encodes_pdf_directly_and_publishes_a_verified_thumbnail(): void
    {
        $binary = (new ExecutableFinder)->find('vips');
        if ($binary === null) {
            $this->markTestSkipped('libvips CLI is unavailable.');
        }
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.pdf_backend', 'vips');
        config()->set('media-studio.processing.document_thumbnails.vips_binary', $binary);
        $w = $this->workspace();
        $file = $this->uploadDocument($w);
        $row = DB::table('fms_renditions')->first();
        $recipe = json_decode($row->recipe, true);
        self::assertSame(VipsPdfThumbnailGenerator::class, $recipe['document_generator']);
        self::assertSame(1, $recipe['vips_concurrency']);
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true])->assertSuccessful();
        $row = DB::table('fms_renditions')->first();
        self::assertSame('ready', $row->state, $row->error_code ?? '');
        self::assertSame('image/webp', $row->mime_type);
        self::assertLessThanOrEqual(480, max($row->width, $row->height));
        self::assertGreaterThan(0, $row->size_bytes);
        $this->getJson($this->url($w, 'entries/'.$file['id']))->assertOk()->assertJsonPath('thumbnailState', 'ready');
    }

    public function test_vips_rasterizes_small_vector_pages_at_the_configured_thumbnail_size(): void
    {
        $binary = (new ExecutableFinder)->find('vips');
        if ($binary === null) {
            $this->markTestSkipped('libvips CLI is unavailable.');
        }
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.pdf_backend', 'vips');
        config()->set('media-studio.processing.document_thumbnails.vips_binary', $binary);
        $path = __DIR__.'/fixtures/documents/small-vector.pdf';
        $profile = app(DocumentThumbnails::class)->recipe((object) [
            'mime_type' => 'application/pdf', 'size_bytes' => filesize($path),
        ]);
        $stream = app(VipsPdfThumbnailGenerator::class)->rasterize($path, $profile);
        try {
            $info = getimagesizefromstring(stream_get_contents($stream));
            self::assertSame([480, 320], array_slice($info, 0, 2));
            self::assertSame('image/webp', $info['mime']);
        } finally {
            fclose($stream);
        }
    }

    public function test_vips_backend_can_encode_avif_without_the_php_image_encoder(): void
    {
        $binary = (new ExecutableFinder)->find('vips');
        if ($binary === null) {
            $this->markTestSkipped('libvips CLI is unavailable.');
        }
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.pdf_backend', 'vips');
        config()->set('media-studio.processing.document_thumbnails.vips_binary', $binary);
        config()->set('media-studio.processing.document_thumbnails.format', 'avif');
        $profile = app(DocumentThumbnails::class)->recipe((object) ['mime_type' => 'application/pdf', 'size_bytes' => 100]);
        $stream = app(VipsPdfThumbnailGenerator::class)->rasterize(__DIR__.'/fixtures/documents/portrait.pdf', $profile);
        try {
            $info = getimagesize(stream_get_meta_data($stream)['uri']);
            self::assertSame('image/avif', $info['mime']);
            self::assertLessThanOrEqual(480, max($info[0], $info[1]));
        } finally {
            fclose($stream);
        }
    }

    public function test_missing_vips_does_not_publish_a_partial_thumbnail(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.pdf_backend', 'vips');
        config()->set('media-studio.processing.document_thumbnails.vips_binary', '/missing/vips');
        $this->uploadDocument($this->workspace());
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true])->assertFailed();
        $row = DB::table('fms_renditions')->first();
        self::assertSame('failed', $row->state);
        self::assertNull($row->object_key);
    }

    public function test_invalid_pdf_backend_is_rejected(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.pdf_backend', 'unknown');
        $this->expectException(\InvalidArgumentException::class);
        app(DocumentThumbnails::class)->recipe((object) ['mime_type' => 'application/pdf', 'size_bytes' => 100]);
    }

    public function test_text_generator_produces_a_small_raster_without_executing_html(): void
    {
        $font = '/System/Library/Fonts/Supplemental/Arial.ttf';
        if (! is_file($font)) {
            $this->markTestSkipped('Unicode test font is unavailable.');
        }
        config()->set('media-studio.processing.document_thumbnails.text_font', $font);
        $input = tmpfile();
        fwrite($input, '<script>fetch("http://127.0.0.1/private")</script><h1>Zażółć gęślą jaźń</h1><p>Thumbnail</p>');
        $stream = app(TextThumbnailGenerator::class)->rasterize(stream_get_meta_data($input)['uri'], ['width' => 480]);
        try {
            self::assertSame([480, 480], array_slice(getimagesizefromstring(stream_get_contents($stream)), 0, 2));
        } finally {
            fclose($input);
            fclose($stream);
        }
    }

    public function test_plain_text_renders_angle_brackets_and_html_stops_at_a_truncated_hidden_block(): void
    {
        $font = '/System/Library/Fonts/Supplemental/Arial.ttf';
        if (! is_file($font) || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Unicode test font is unavailable.');
        }
        config()->set('media-studio.processing.document_thumbnails.text_font', $font);
        $input = tmpfile();
        fwrite($input, '<script>omitted if the file is HTML');
        $path = stream_get_meta_data($input)['uri'];
        $generator = app(TextThumbnailGenerator::class);
        $text = $generator->rasterize($path, ['width' => 480, 'source_extension' => 'txt']);
        $html = $generator->rasterize($path, ['width' => 480, 'source_extension' => 'html']);
        try {
            self::assertNotSame(hash_file('sha256', stream_get_meta_data($html)['uri']), hash_file('sha256', stream_get_meta_data($text)['uri']));
            $htmlImage = imagecreatefromstring(stream_get_contents($html));
            self::assertSame('white', $this->documentInk($htmlImage));
            self::assertSame('visible', $this->documentInk(imagecreatefromstring(stream_get_contents($text))));
        } finally {
            fclose($input);
            fclose($text);
            fclose($html);
        }
    }

    private function documentInk(\GdImage $image): string
    {
        for ($y = 24; $y < 70; $y++) {
            for ($x = 24; $x < 400; $x++) {
                if (imagecolorat($image, $x, $y) !== 0xffffff) {
                    return 'visible';
                }
            }
        }

        return 'white';
    }

    public function test_office_generator_requires_explicit_isolated_worker_configuration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('document_isolation_required');
        app(OfficeThumbnailGenerator::class)->rasterize('/not-read', []);
    }

    public static function officeFormats(): iterable
    {
        foreach (['docx', 'xlsx', 'pptx'] as $extension) {
            yield $extension => [$extension];
        }
    }

    #[DataProvider('officeFormats')]
    public function test_real_office_fixture_produces_only_a_small_raster(string $extension): void
    {
        $finder = new ExecutableFinder;
        $binary = getenv('MEDIA_STUDIO_TEST_SOFFICE') ?: ($finder->find('soffice') ?? $finder->find('libreoffice') ?? '');
        $pdfBinary = $finder->find('pdftoppm') ?? '';
        if (! is_executable($binary) || ! is_executable($pdfBinary)) {
            $this->markTestSkipped('Office integration tools are unavailable.');
        }
        // Trusted fixture: this exercises conversion, not container/network isolation.
        config()->set('media-studio.processing.document_thumbnails.office_isolated_worker', true);
        config()->set('media-studio.processing.document_thumbnails.office_binary', $binary);
        config()->set('media-studio.processing.document_thumbnails.pdf_binary', $pdfBinary);
        $stream = app(OfficeThumbnailGenerator::class)->rasterize(__DIR__.'/fixtures/documents/sample.'.$extension, [
            'source_extension' => $extension, 'width' => 480, 'timeout' => 30, 'max_raster_bytes' => 8388608,
        ]);
        try {
            $info = getimagesizefromstring(stream_get_contents($stream));
            self::assertLessThanOrEqual(480, max($info[0], $info[1]));
            self::assertSame('image/png', $info['mime']);
        } finally {
            fclose($stream);
        }
    }

    public function test_disabled_pending_work_does_not_execute_or_advertise_polling(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        $w = $this->workspace();
        $file = $this->uploadDocument($w);
        config()->set('media-studio.processing.document_thumbnails.enabled', false);
        $this->artisan('media-studio:renditions:reconcile', ['--documents' => true])->assertSuccessful();
        self::assertSame(0, (int) DB::table('fms_renditions')->value('attempts'));
        $this->getJson($this->url($w, 'entries/'.$file['id']))->assertOk()->assertJsonPath('thumbnailState', 'none');
    }

    public function test_model_profile_overrides_output_without_changing_global_settings(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.model_profiles.CompanyDocument', ['edge' => 600, 'format' => 'avif', 'quality' => 55]);
        $entry = (object) ['mime_type' => 'application/pdf', 'size_bytes' => 100, 'name' => 'page.pdf'];
        $profile = app(DocumentThumbnails::class)->recipe($entry, 'CompanyDocument');
        self::assertSame([600, 'avif', 55], [$profile['width'], $profile['format'], $profile['quality']]);
        self::assertSame(480, app(DocumentThumbnails::class)->recipe($entry)['width']);
    }

    public function test_profile_is_bounded_and_inline_requires_explicit_admission(): void
    {
        config()->set('media-studio.processing.document_thumbnails.enabled', true);
        config()->set('media-studio.processing.document_thumbnails.execution', 'inline');
        $this->expectException(\InvalidArgumentException::class);
        app(DocumentThumbnails::class)->recipe((object) ['mime_type' => 'application/pdf', 'size_bytes' => 100]);
    }
}

final class FixtureDocumentGenerator implements ThumbnailGenerator
{
    public function rasterize(string $sourcePath, array $profile): mixed
    {
        $image = imagecreatetruecolor(240, 480);
        $output = tmpfile();
        imagepng($image, $output);
        rewind($output);

        return $output;
    }
}

final class FailingDocumentRendererFixture implements ThumbnailGenerator
{
    public function rasterize(string $sourcePath, array $profile): mixed
    {
        throw new \RuntimeException('document_render_failed');
    }
}
