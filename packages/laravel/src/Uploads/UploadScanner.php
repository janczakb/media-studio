<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Uploads;

interface UploadScanner
{
    /**
     * Return false for a positive detection and throw if a clean verdict is
     * unavailable. The caller retains ownership of the input stream.
     *
     * @param  resource  $stream
     */
    public function isClean($stream, int $size, string $sha256): bool;
}
