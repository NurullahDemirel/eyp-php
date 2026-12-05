<?php

declare(strict_types=1);

namespace Eyp\Creation;

use Eyp\Version;

interface SignatureVerifier
{
    /**
     * Verify the integrated signature, its exact embedded content, trust chain,
     * revocation, timestamps and applicable CAdES profile; throw on any failure
     * or when verification cannot be completed.
     */
    public function assertValid(string $signature, string $expectedContent, Version $version): void;
}
