<?php

declare(strict_types=1);

namespace Eyp\Digest;

enum DigestStatus: string
{
    case Match = 'match';
    case Mismatch = 'mismatch';
    case Missing = 'missing';
    case External = 'external';
    case UnsupportedAlgorithm = 'unsupported_algorithm';
}
