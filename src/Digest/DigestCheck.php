<?php

declare(strict_types=1);

namespace Eyp\Digest;

final readonly class DigestCheck
{
    public function __construct(
        public string $uri,
        public string $algorithm,
        public DigestStatus $status,
    ) {
    }
}
