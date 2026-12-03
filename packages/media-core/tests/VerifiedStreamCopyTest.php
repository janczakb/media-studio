<?php

declare(strict_types=1);

namespace UseFlex\MediaCore\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UseFlex\MediaCore\Storage\VerifiedStreamCopy;

final class VerifiedStreamCopyTest extends TestCase
{
    public static function sources(): iterable
    {
        yield 'valid' => ['abc', 3, hash('sha256', 'abc'), null, 'abc'];
        yield 'wrong digest at the same size' => ['abd', 3, hash('sha256', 'abc'), 'source_changed', 'abd'];
        yield 'truncated' => ['ab', 3, null, 'source_changed', 'ab'];
        yield 'trailing bytes are not staged' => ['abcd-longer-source', 3, null, 'source_changed', 'abc'];
    }

    #[DataProvider('sources')]
    public function test_stages_only_the_recorded_bytes_and_validates_the_original(
        string $bytes, int $size, ?string $digest, ?string $failure, string $staged,
    ): void {
        $input = fopen('php://temp', 'w+b');
        $output = tmpfile();
        fwrite($input, $bytes);
        rewind($input);
        try {
            $error = null;
            try {
                VerifiedStreamCopy::copy($input, $output, $size, $digest);
            } catch (\RuntimeException $exception) {
                $error = $exception->getMessage();
            }
            self::assertSame($failure, $error);
            rewind($output);
            self::assertSame($staged, stream_get_contents($output));
            self::assertLessThanOrEqual($size + 1, ftell($input));
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    public function test_copy_finishes_short_writes_without_losing_bytes(): void
    {
        stream_wrapper_register('fms-short-write', ShortWriteFixture::class);
        $input = fopen('php://temp', 'w+b');
        $output = fopen('fms-short-write://fixture', 'wb');
        ShortWriteFixture::$bytes = '';
        ShortWriteFixture::$steps = [2, 0, 3];
        fwrite($input, 'hello');
        rewind($input);
        try {
            VerifiedStreamCopy::copy($input, $output, 5, hash('sha256', 'hello'));
            self::assertSame('hello', ShortWriteFixture::$bytes);
        } finally {
            fclose($input);
            fclose($output);
            stream_wrapper_unregister('fms-short-write');
        }
    }

    public function test_zero_progress_aborts_the_copy(): void
    {
        stream_wrapper_register('fms-short-write', ShortWriteFixture::class);
        $output = fopen('fms-short-write://fixture', 'wb');
        ShortWriteFixture::$steps = [0];
        $this->expectExceptionMessage('source_unavailable');
        try {
            VerifiedStreamCopy::writeFully($output, 'sample');
        } finally {
            fclose($output);
            stream_wrapper_unregister('fms-short-write');
        }
    }
}

final class ShortWriteFixture
{
    public mixed $context;

    public static array $steps = [];

    public static string $bytes = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $bytes): int
    {
        $limit = min(strlen($bytes), array_shift(self::$steps) ?? strlen($bytes));
        self::$bytes .= substr($bytes, 0, $limit);

        return $limit;
    }

    public function stream_flush(): bool
    {
        return true;
    }
}
