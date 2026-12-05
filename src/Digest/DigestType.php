<?php

declare(strict_types=1);

namespace Eyp\Digest;

enum DigestType: string
{
    case Package = 'PaketOzeti';
    case Final = 'NihaiOzet';
    case Initial = 'ParafOzeti';
}
