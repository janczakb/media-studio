<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Uploads;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class UploadQuarantine
{
    public function assertClean(string $disk, string $object, int $size, string $sha256): void
    {
        $scanner = config('media-studio.upload.quarantine.scanner');
        if ($scanner === null) {
            return;
        }

        abort_if($size > (int) config('media-studio.upload.quarantine.max_bytes', 104857600), 422, 'This file exceeds the upload scan size limit.');
        $stream = null;
        try {
            $verifier = is_string($scanner) ? app($scanner) : null;
            if (! $verifier instanceof UploadScanner) {
                throw new RuntimeException('Configure a scanner that implements UploadScanner.');
            }

            $stream = Storage::disk($disk)->readStream($object);
            if (! is_resource($stream)) {
                throw new RuntimeException('The staged upload could not be opened.');
            }
            $clean = $verifier->isClean($stream, $size, $sha256);
        } catch (Throwable $error) {
            report($error);
            abort(503, 'File scanning is temporarily unavailable. Try uploading again later.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        abort_unless($clean, 422, 'The file did not pass the upload scan.');
    }
}
