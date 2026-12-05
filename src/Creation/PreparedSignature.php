<?php

declare(strict_types=1);

namespace Eyp\Creation;

use Eyp\Version;

final readonly class PreparedSignature
{
    /** @param array<string, string> $signedParts */
    public function __construct(
        public Version $version,
        public string $packageId,
        public array $signedParts,
        public string $packageDigest,
    ) {
    }
}
