<?php

declare(strict_types=1);

namespace Eyp\Inspection;

final readonly class Component
{
    public function __construct(
        public string $kind,
        public string $relationshipId,
        public string $relationshipType,
        public ?string $sourcePart,
        public ?string $partName,
        public ?string $contentType,
        public ?string $externalTarget,
    ) {
    }
}
