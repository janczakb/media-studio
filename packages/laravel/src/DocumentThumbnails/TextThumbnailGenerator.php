<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\DocumentThumbnails;

use RuntimeException;

/** A bounded text-only thumbnail. HTML is parsed as text, never executed. */
final class TextThumbnailGenerator implements ThumbnailGenerator
{
    public function rasterize(string $sourcePath, array $profile): mixed
    {
        $font = config('media-studio.processing.document_thumbnails.text_font');
        if (! extension_loaded('gd') || ! function_exists('imagettftext') || ! is_string($font) || ! is_file($font)) {
            throw new RuntimeException('document_font_unavailable');
        }
        $text = file_get_contents($sourcePath, false, null, 0, 65536);
        if ($text === false) {
            throw new RuntimeException('source_unavailable');
        }
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $extension = $profile['source_extension'] ?? '';
        if (in_array($extension, ['', 'htm', 'html', 'xhtml'], true)) {
            // Strip active and hidden HTML, including a block truncated by the input limit.
            $text = preg_replace('~<(script|style|iframe|object|svg)\b[^>]*>.*?(?:</\1\s*>|\z)~is', '', $text);
            $text = preg_replace('~</(?:p|div|h[1-6]|li|tr)>|<br\s*/?>~i', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);
        $text = preg_replace('/[\x00-\x08\x0B-\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $edge = min(1200, $profile['width']);
        $image = imagecreatetruecolor($edge, $edge);
        $white = imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 40, 40, 45);
        imagefill($image, 0, 0, $white);
        $fontSize = max(8, (int) round($edge / 38));
        $margin = max(12, (int) round($edge / 20));
        $y = $margin + $fontSize;
        $lineHeight = (int) ceil($fontSize * 1.65);
        $maxWidth = $edge - 2 * $margin;
        foreach (explode("\n", $text) as $paragraph) {
            preg_match_all('/\X/u', mb_substr($paragraph, 0, 4096), $matches);
            $glyphs = $matches[0];
            $count = count($glyphs);
            $offset = 0;
            do {
                if ($y > $edge - $margin) {
                    break 2;
                }
                $length = $this->fittingPrefix($glyphs, $offset, $count - $offset, $font, $fontSize, $maxWidth);
                $end = $offset + $length;
                if ($end < $count && trim($glyphs[$end]) !== '') {
                    // Prefer a word boundary. Long URLs and unbroken words still wrap by grapheme.
                    for ($boundary = $end - 1; $boundary > $offset; $boundary--) {
                        if (trim($glyphs[$boundary]) === '' && trim($glyphs[$boundary - 1]) !== '') {
                            $end = $boundary;
                            break;
                        }
                    }
                }
                $line = rtrim(implode('', array_slice($glyphs, $offset, $end - $offset)));
                if ($line !== '') {
                    imagettftext($image, $fontSize, 0, $margin, $y, $ink, $font, $line);
                }
                $offset = $end;
                while ($offset < $count && trim($glyphs[$offset]) === '') {
                    $offset++;
                }
                $y += $lineHeight;
            } while ($offset < $count);
        }
        $output = tmpfile();
        if (! is_resource($output)) {
            throw new RuntimeException('document_temp_failed');
        }
        if (! imagepng($image, $output, 1)) {
            fclose($output);
            throw new RuntimeException('document_render_failed');
        }
        rewind($output);

        return $output;
    }

    private function fittingPrefix(array $glyphs, int $offset, int $count, string $font, int $size, int $width): int
    {
        if ($count <= 1) {
            return $count;
        }
        $fits = static function (int $length) use ($glyphs, $offset, $font, $size, $width): bool {
            $box = imagettfbbox($size, 0, $font, implode('', array_slice($glyphs, $offset, $length)));
            if ($box === false) {
                throw new RuntimeException('document_font_unavailable');
            }

            return $box[2] - $box[0] <= $width;
        };
        $low = 1;
        $high = min(16, $count);
        while ($fits($high)) {
            if ($high === $count) {
                return $count;
            }
            $low = $high;
            $high = min($count, $high * 2);
        }
        while ($low + 1 < $high) {
            $mid = intdiv($low + $high, 2);
            if ($fits($mid)) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }
}
