<?php

declare(strict_types=1);

namespace Eyp\Opc;

final readonly class Relationship
{
    public function __construct(
        public string $id,
        public string $type,
        public string $target,
        public bool $external,
        public ?string $partName,
    ) {
    }
}
