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
}
