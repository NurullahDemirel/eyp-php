<?php

declare(strict_types=1);

namespace Eyp\Digest;

final readonly class DigestReport
{
    /** @param non-empty-list<DigestCheck> $checks */
    public function __construct(
        public string $packageId,
        public string $component,
        public int $schemaMajor,
        public array $checks,
    ) {
    }
}
