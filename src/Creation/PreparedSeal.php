<?php

declare(strict_types=1);

namespace Eyp\Creation;

use Eyp\Version;

final readonly class PreparedSeal
{
    /** @param array<string, string> $coveredParts */
    public function __construct(
        public Version $version,
        public string $packageId,
        public array $coveredParts,
        public string $finalDigest,
    ) {
    }
}
