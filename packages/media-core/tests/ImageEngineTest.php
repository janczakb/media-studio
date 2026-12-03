<?php

declare(strict_types=1);

namespace UseFlex\MediaCore\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UseFlex\MediaCore\Images\EncodedImageVerifier;
use UseFlex\MediaCore\Images\GdImageRenderer;
use UseFlex\MediaCore\Images\ImageGeometry;
use UseFlex\MediaCore\Images\ImagePreset;

final class ImageEngineTest extends TestCase
{
    private function preset(string $fit): ImagePreset
    {
        return new ImagePreset('thumb', ['width' => 400, 'height' => 400, 'fit' => $fit, 'format' => 'webp', 'quality' => 80, 'upscale' => false, 'background' => '#ffffff', 'position' => 'center']);
    }

    public static function geometries(): iterable
    {
        yield 'landscape' => [1600, 800, 'contain', 400, 200];
        yield 'portrait' => [800, 1600, 'contain', 200, 400];
        yield 'no enlargement' => [100, 50, 'contain', 100, 50];
        yield 'center crop' => [1600, 800, 'cover', 400, 400];
        yield 'padded canvas' => [1600, 800, 'pad', 400, 400];
    }

    #[DataProvider('geometries')]
    public function test_geometry_preserves_existing_fit_and_upscale_contract(int $width, int $height, string $fit, int $expectedWidth, int $expectedHeight): void
    {
        $geometry = ImageGeometry::forPreset($width, $height, $this->preset($fit));
        self::assertSame([$expectedWidth, $expectedHeight], array_slice($geometry, 0, 2));
    }

    public function test_real_renderer_uses_explicit_budget_and_verifies_actual_bytes(): void
    {
        if (! GdImageRenderer::supports('webp')) {
            self::markTestSkipped('GD WebP encoder required.');
        }
        $source = imagecreatetruecolor(80, 40);
        $output = tmpfile();
        try {
            $dimensions = (new GdImageRenderer(67108864))->render($source, $this->preset('contain'), $output);
            self::assertSame(['width' => 80, 'height' => 40], $dimensions);
            (new EncodedImageVerifier)->verify($output, 'image/webp', $dimensions);
            self::assertGreaterThan(0, fstat($output)['size']);
            $this->expectException(\RuntimeException::class);
            (new EncodedImageVerifier)->verify($output, 'image/avif', $dimensions);
        } finally {
            fclose($output);
        }
    }

    public static function mirroredExifOrientations(): iterable
    {
        yield 'transpose' => [5, [32, 160, 96, 224]];
        yield 'transverse' => [7, [224, 96, 160, 32]];
    }

    #[DataProvider('mirroredExifOrientations')]
    public function test_mirrored_exif_orientations_match_the_display_coordinates(int $orientation, array $expected): void
    {
        if (! function_exists('exif_read_data') || ! GdImageRenderer::supports('jpeg')) {
            self::markTestSkipped('GD JPEG and EXIF are required.');
        }

        $image = imagecreatetruecolor(24, 16);
        foreach ([32, 96, 160, 224] as $index => $gray) {
            $x = ($index % 2) * 12;
            $y = intdiv($index, 2) * 8;
            imagefilledrectangle($image, $x, $y, $x + 11, $y + 7, imagecolorallocate($image, $gray, $gray, $gray));
        }

        $file = tmpfile();
        try {
            imagejpeg($image, $file, 95);
            rewind($file);
            $jpeg = stream_get_contents($file);
            $tiff = 'MM'.pack('nNnnnNnnN', 42, 8, 1, 0x112, 3, 1, $orientation, 0, 0);
            $exif = "Exif\0\0".$tiff;
            rewind($file);
            fwrite($file, substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
            fflush($file);

            $path = stream_get_meta_data($file)['uri'];
            self::assertSame($orientation, exif_read_data($path, 'IFD0')['Orientation']);
            $oriented = (new GdImageRenderer)->open($path, 1000);
            self::assertSame([16, 24], [imagesx($oriented), imagesy($oriented)]);
            foreach ([[4, 6], [12, 6], [4, 18], [12, 18]] as $index => [$x, $y]) {
                self::assertEqualsWithDelta($expected[$index], imagecolorat($oriented, $x, $y) & 255, 4);
            }
        } finally {
            fclose($file);
        }
    }

    public function test_images_already_at_output_size_keep_transparency_without_a_resampling_canvas(): void
    {
        if (! GdImageRenderer::supports('webp')) {
            self::markTestSkipped('GD WebP encoder required.');
        }
        $image = imagecreatetruecolor(256, 256);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 32, 128, 224, 63));
        $output = tmpfile();
        try {
            // Fits the source and encoder allowance but leaves no room for a second canvas.
            (new GdImageRenderer(16 * 1024 * 1024 + 256 * 256 * 12))->render($image, $this->preset('contain'), $output);
            rewind($output);
            $decoded = imagecreatefromstring(stream_get_contents($output));
            self::assertEqualsWithDelta(63, (imagecolorat($decoded, 128, 128) >> 24) & 127, 1);
        } finally {
            fclose($output);
        }
    }

    public function test_memory_budget_is_enforced_without_reading_laravel_config(): void
    {
        if (! GdImageRenderer::supports('webp')) {
            self::markTestSkipped('GD WebP encoder required.');
        }
        $output = tmpfile();
        try {
            $this->expectExceptionMessage('image_memory_limit');
            (new GdImageRenderer(1))->render(imagecreatetruecolor(80, 40), $this->preset('contain'), $output);
        } finally {
            fclose($output);
        }
    }
}
