<?php

declare(strict_types=1);

namespace UseFlex\MediaCore\Storage;

use RuntimeException;

final class VerifiedStreamCopy
{
    /** @param resource $input @param resource $output */
    public static function copy(mixed $input, mixed $output, int $expected, ?string $sha256): void
    {
        if ($expected < 0 || ($sha256 !== null && ! preg_match('/\A[a-f0-9]{64}\z/', $sha256))) {
            throw new RuntimeException('source_changed');
        }

        $remaining = $expected;
        $hash = $sha256 === null ? null : hash_init('sha256');
        while ($remaining > 0) {
            $chunk = fread($input, min(1_048_576, $remaining));
            if ($chunk === false || ($chunk === '' && ! feof($input))) {
                throw new RuntimeException('source_unavailable');
            }
            if ($chunk === '') {
                throw new RuntimeException('source_changed');
            }
            $length = strlen($chunk);
            self::writeFully($output, $chunk);
            $remaining -= $length;
            if ($hash !== null) {
                hash_update($hash, $chunk);
            }
        }

        if (! feof($input)) {
            $extra = fread($input, 1);
            if ($extra === false || ($extra === '' && ! feof($input))) {
                throw new RuntimeException('source_unavailable');
            }
            if ($extra !== '') {
                throw new RuntimeException('source_changed');
            }
        }
        if ($hash !== null && ! hash_equals($sha256, hash_final($hash))) {
            throw new RuntimeException('source_changed');
        }
        if (! fflush($output)) {
            throw new RuntimeException('source_unavailable');
        }
    }

    /** @param resource $output */
    public static function writeFully(mixed $output, string $bytes): void
    {
        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($output, $offset === 0 ? $bytes : substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('source_unavailable');
            }
            $offset += $written;
        }
    }
}
