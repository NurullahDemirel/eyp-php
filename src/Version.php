<?php

declare(strict_types=1);

namespace Eyp;

enum Version: string
{
    case V1_3 = '1.3';
    case V2_0 = '2.0';
    case V2_1 = '2.1';

    public function schemaMajor(): int
    {
        return $this === self::V1_3 ? 1 : 2;
    }
}
