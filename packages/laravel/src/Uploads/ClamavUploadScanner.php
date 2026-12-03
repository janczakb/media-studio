<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Uploads;

use RuntimeException;

final class ClamavUploadScanner implements UploadScanner
{
    public function available(): bool
    {
        $socket = @stream_socket_client($this->endpoint(), timeout: 1);
        if ($socket === false) {
            return false;
        }

        try {
            $deadline = microtime(true) + 1;
            $this->write($socket, "nPING\n", $deadline);
            $this->timeout($socket, $deadline);

            return fgets($socket, 32) === "PONG\n";
        } finally {
            fclose($socket);
        }
    }

    public function isClean($stream, int $size, string $sha256): bool
    {
        $timeout = max(1, min(120, (int) config('media-studio.upload.quarantine.timeout_seconds', 30)));
        $deadline = microtime(true) + $timeout;
        $socket = @stream_socket_client($this->endpoint(), timeout: min($timeout, 5));
        if ($socket === false) {
            throw new RuntimeException('The upload scanner is unavailable.');
        }

        try {
            $this->write($socket, "zINSTREAM\0", $deadline);
            $hash = hash_init('sha256');
            $remaining = $size;
            while ($remaining > 0) {
                $this->remaining($deadline);
                $chunk = fread($stream, min($remaining, 65536));
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('The staged upload could not be read.');
                }

                $length = strlen($chunk);
                $remaining -= $length;
                hash_update($hash, $chunk);
                $this->write($socket, pack('N', $length).$chunk, $deadline);
            }

            if (fread($stream, 1) !== '' || ! hash_equals($sha256, hash_final($hash))) {
                throw new RuntimeException('The staged upload changed before scanning completed.');
            }
            $this->write($socket, pack('N', 0), $deadline);

            $reply = '';
            while (strlen($reply) < 4096) {
                $this->timeout($socket, $deadline);
                $part = fread($socket, 4096 - strlen($reply));
                if ($part === false || $part === '') {
                    break;
                }
                $reply .= $part;
                if (str_ends_with($reply, "\0")) {
                    return match (true) {
                        $reply === "stream: OK\0" => true,
                        preg_match('/\Astream: [^\r\n\x00]+ FOUND\x00\z/', $reply) === 1 => false,
                        default => throw new RuntimeException('The upload scanner returned an invalid verdict.'),
                    };
                }
            }

            throw new RuntimeException('The upload scanner returned an incomplete verdict.');
        } finally {
            fclose($socket);
        }
    }

    private function endpoint(): string
    {
        $endpoint = config('media-studio.upload.quarantine.endpoint');
        if (! is_string($endpoint) || (! str_starts_with($endpoint, 'unix:///') && ! str_starts_with($endpoint, 'tcp://'))) {
            throw new RuntimeException('Configure a private ClamAV socket.');
        }

        return $endpoint;
    }

    private function write($socket, string $frame, float $deadline): void
    {
        while ($frame !== '') {
            $this->timeout($socket, $deadline);
            $written = fwrite($socket, $frame);
            if ($written === false || $written === 0) {
                throw new RuntimeException('The upload scanner did not accept the input.');
            }
            $frame = substr($frame, $written);
        }
    }

    private function timeout($socket, float $deadline): void
    {
        $remaining = (int) ceil($this->remaining($deadline) * 1000000);
        stream_set_timeout($socket, intdiv($remaining, 1000000), $remaining % 1000000);
    }

    private function remaining(float $deadline): float
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('The upload scan timed out.');
        }

        return $remaining;
    }
}
