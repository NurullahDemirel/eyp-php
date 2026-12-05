<?php

declare(strict_types=1);

namespace Eyp\Archive;

use InvalidArgumentException;

final readonly class ArchiveLimits
{
    public function __construct(
        public int $maxArchiveBytes = 268435456,
        public int $maxEntries = 10000,
        public int $maxEntryBytes = 268435456,
        public int $maxTotalBytes = 536870912,
        public int $maxCompressionRatio = 1000,
    ) {
        if (
            $maxArchiveBytes < 1 || $maxEntries < 1 || $maxEntryBytes < 1
            || $maxTotalBytes < 1 || $maxCompressionRatio < 1
        ) {
            throw new InvalidArgumentException('Archive limits must be positive.');
        }
    }
}
