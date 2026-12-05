<?php

declare(strict_types=1);

namespace Eyp\Archive;

final readonly class ArchiveEntry
{
    public function __construct(
        public string $name,
        public int $size,
        public int $compressedSize,
        public bool $directory,
    ) {
    }
}
