<?php

declare(strict_types=1);

namespace UseFlex\MediaCore\Transfers;

use InvalidArgumentException;
use RuntimeException;
use UseFlex\MediaCore\Storage\VerifiedStreamCopy;

/** Dedicated local staging. Never accepts a client-provided filesystem path. */
final readonly class LocalPartStore
{
    public function __construct(private string $root) {}

    public function directory(string $session): string
    {
        if (! preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $session)) {
            throw new InvalidArgumentException('Invalid upload session identity.');
        }

        return rtrim($this->root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$session;
    }

    /** @param resource $input @return array{size: int, sha256: string} */
    public function write(string $session, int $index, mixed $input, int $expected, ?string $expectedHash = null): array
    {
        if (! is_resource($input) || $index < 0 || $expected < 0) {
            throw new InvalidArgumentException('Invalid upload part.');
        }
        $dir = $this->directory($session);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Could not create upload staging.');
        }
        [$temporary, $out] = $this->temporaryFile($dir, 'part-');
        $size = 0;
        $hash = hash_init('sha256');
        try {
            while (! feof($input)) {
                $bytes = fread($input, min(65535, $expected - $size) + 1);
                if ($bytes === false || ($bytes === '' && ! feof($input))) {
                    throw new RuntimeException('Could not read upload bytes.');
                }
                $size += strlen($bytes);
                if ($size > $expected) {
                    throw new InvalidArgumentException('Upload part is larger than expected.');
                }
                hash_update($hash, $bytes);
                try {
                    VerifiedStreamCopy::writeFully($out, $bytes);
                } catch (RuntimeException $error) {
                    throw new RuntimeException('Could not persist upload bytes.', previous: $error);
                }
            }
            if ($size !== $expected) {
                throw new InvalidArgumentException('Upload part is incomplete.');
            }
            $sha256 = hash_final($hash);
            if ($expectedHash !== null && ! hash_equals($expectedHash, $sha256)) {
                throw new InvalidArgumentException('Upload part checksum mismatch.');
            }
            if (! fflush($out)) {
                throw new RuntimeException('Could not persist upload bytes.');
            }
            fclose($out);
            $out = null;
            if (! rename($temporary, $dir.DIRECTORY_SEPARATOR.$index.'.part')) {
                throw new RuntimeException('Could not accept upload part.');
            }

            return ['size' => $size, 'sha256' => $sha256];
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param iterable<object> $parts */
    public function assemble(string $session, iterable $parts): string
    {
        $directory = $this->directory($session);
        [$path, $out] = $this->temporaryFile($directory, 'assembled-');
        $complete = false;
        try {
            foreach ($parts as $part) {
                $input = fopen($directory.DIRECTORY_SEPARATOR.$part->part_index.'.part', 'rb');
                if (! is_resource($input)) {
                    throw new RuntimeException('An accepted upload part is missing.');
                }
                try {
                    VerifiedStreamCopy::copy($input, $out, (int) $part->size_bytes, $part->sha256);
                } catch (RuntimeException $error) {
                    $message = $error->getMessage() === 'source_changed'
                        ? 'Staged part failed its integrity check.'
                        : 'Could not assemble staged part.';
                    throw new RuntimeException($message, previous: $error);
                } finally {
                    fclose($input);
                }
            }
            $complete = true;

            return $path;
        } finally {
            fclose($out);
            if (! $complete) {
                unlink($path);
            }
        }
    }

    /** @return array{string, resource} */
    private function temporaryFile(string $directory, string $prefix): array
    {
        $resolved = realpath($directory);
        if ($resolved === false || ! is_dir($resolved)) {
            throw new RuntimeException('The upload staging directory is unavailable.');
        }
        $path = tempnam($resolved, $prefix);
        if ($path === false) {
            throw new RuntimeException('Could not open upload staging.');
        }
        $stream = dirname($path) === $resolved ? fopen($path, 'wb') : false;
        if (! is_resource($stream)) {
            unlink($path);
            throw new RuntimeException('Could not open upload staging.');
        }

        return [$path, $stream];
    }

    public function clear(string $session): void
    {
        $dir = $this->directory($session);
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \DirectoryIterator($dir) as $file) {
            if ($file->isDot()) {
                continue;
            }
            if ($file->isFile() && ! unlink($file->getPathname())) {
                throw new RuntimeException('Could not remove expired upload data.');
            }
        }
        if (! rmdir($dir)) {
            throw new RuntimeException('Could not remove upload staging directory.');
        }
    }
}
