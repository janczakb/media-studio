<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Library;

final readonly class CopiedOriginal
{
    public function __construct(
        public string $versionId,
        public string $sha256,
        public bool $versionInFingerprint = true,
    ) {}
}
