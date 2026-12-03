<?php

declare(strict_types=1);

namespace UseFlex\MediaCore\Video;

use InvalidArgumentException;
use RuntimeException;
use UseFlex\MediaCore\Process\ProcessExecutor;

final class VideoRenderer
{
    public function __construct(private readonly ProcessExecutor $processes, private readonly ?string $ffmpeg, private readonly int $maxOutputBytes = 268435456) {}

    private const DEMUXERS = [
        'video/mp4' => 'mov',
        'video/quicktime' => 'mov',
        'video/x-m4v' => 'mov',
        'video/webm' => 'matroska',
        'video/x-matroska' => 'matroska',
        'video/x-msvideo' => 'avi',
        'video/avi' => 'avi',
        'video/mpeg' => 'mpeg',
        'video/ogg' => 'ogg',
    ];

    public static function supports(string $mime): bool
    {
        return isset(self::DEMUXERS[$mime]);
    }

    /** @param resource $output */
    public function render(string $source, string $mime, array $recipe, mixed $output): array
    {
        $binary = $this->ffmpeg;
        if (! is_string($binary) || ! str_starts_with($binary, '/') || ! is_executable($binary) || ! isset(self::DEMUXERS[$mime])) {
            throw new RuntimeException('encoder_unavailable');
        }
        $poster = $recipe['role'] === 'poster';
        $encoder = $poster ? $this->posterOptions($recipe) : [
            '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast', '-threads', '2',
            '-crf', (string) $recipe['crf'], '-pix_fmt', 'yuv420p', '-c:a', 'aac',
            '-b:a', '128k', '-movflags', '+faststart', '-f', 'mp4',
        ];
        $edge = (int) $recipe['edge'];
        $width = "min(iw,{$edge})";
        $height = "min(ih,{$edge})";
        // Still images have square pixels. Use the display aspect ratio for
        // anamorphic inputs without increasing either source dimension.
        $filter = $poster
            ? "scale=w='max(1,trunc(min({$width},{$height}*dar)))':h='max(1,trunc(min({$height},{$width}/dar)))',setsar=1"
            : "scale=w='{$width}':h='{$height}':force_original_aspect_ratio=decrease:force_divisible_by=2";
        $destination = stream_get_meta_data($output)['uri'];
        if ($source === $destination || (realpath($source) !== false && realpath($source) === realpath($destination))) {
            throw new InvalidArgumentException('Video output must not replace its input.');
        }
        $input = [
            $binary, '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-protocol_whitelist', 'file',
            '-max_alloc', '67108864', '-filter_threads', '1', '-threads', '2', '-f', self::DEMUXERS[$mime],
        ];
        $mapping = [
            '-i', $source, '-map', '0:V:0', '-map_metadata', ($recipe['strip_metadata'] ?? true) ? '-1' : '0',
            '-map_chapters', '-1', '-sn', '-dn',
        ];
        if ($poster) {
            return $this->renderPoster($input, $mapping, $filter, $encoder, $destination, $recipe['mime'], $output);
        }
        $this->processes->writeFile([...$input, ...$mapping, '-vf', $filter, ...$encoder, $destination], 75, $destination,
            max(1048576, min(1073741824, $this->maxOutputBytes)));

        return [];
    }

    /** @param resource $output */
    private function renderPoster(array $input, array $mapping, string $scale, array $encoder, string $destination, string $mime, mixed $output): array
    {
        $deadline = hrtime(true) + 12_000_000_000;
        $firstVisibleFrame = 'trim=end_frame=24,'.$scale.',blackframe=amount=0:threshold=24,metadata=mode=select:key=lavfi.blackframe.pblack:value=98:function=less';
        $maximum = 2 * 1024 * 1024;
        try {
            $this->processes->writeFile([
                ...$input, '-t', '0.75', ...$mapping, '-vf', $firstVisibleFrame, ...$encoder, $destination,
            ], 12, $destination, $maximum, 'video_poster_empty');
            $info = @getimagesize($destination);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'video_poster_empty') {
                throw $error;
            }
            $info = false;
        }
        if ($info === false || $info['mime'] !== $mime) {
            $remaining = intdiv($deadline - hrtime(true), 1_000_000_000);
            if ($remaining < 1 || ! ftruncate($output, 0) || ! rewind($output)) {
                throw new RuntimeException('encoding_failed');
            }
            $this->processes->writeFile([...$input, ...$mapping, '-vf', $scale, ...$encoder, $destination],
                $remaining, $destination, $maximum);
            $info = @getimagesize($destination);
        }
        if ($info === false || $info['mime'] !== $mime) {
            throw new RuntimeException('encoding_failed');
        }

        return ['width' => $info[0], 'height' => $info[1]];
    }

    private function posterOptions(array $recipe): array
    {
        $quality = max(1, min(100, (int) ($recipe['quality'] ?? 78)));

        return match ($recipe['mime']) {
            'image/webp' => ['-an', '-frames:v', '1', '-c:v', 'libwebp', '-threads', '2',
                '-quality', (string) $quality, '-f', 'webp'],
            'image/avif' => ['-an', '-frames:v', '1', '-c:v', 'libaom-av1', '-threads', '2',
                '-pix_fmt', 'yuv420p', '-still-picture', '1', '-cpu-used', '6', '-b:v', '0',
                '-crf', (string) round((100 - $quality) * 63 / 100), '-f', 'avif'],
            default => throw new RuntimeException('encoder_unavailable'),
        };
    }
}
