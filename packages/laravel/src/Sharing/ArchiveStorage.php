<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ArchiveStorage
{
    public const RECOVERY_MINUTES = 70;

    public static function ownsKey(string $id, string $key): bool
    {
        return preg_match('~\Aflex-media-studio/archives/'.preg_quote($id, '~').'-[a-f0-9]{32}\.zip\z~', $key) === 1;
    }

    public static function delete(string $id, string $diskName, string $key): void
    {
        if (! self::ownsKey($id, $key)) {
            throw new RuntimeException('Invalid archive storage identity.');
        }
        $disk = Storage::disk($diskName);
        if (! $disk->delete($key) && $disk->exists($key)) {
            throw new RuntimeException('The storage provider did not delete the archive.');
        }
    }
}
