<?php

declare(strict_types=1);

namespace Eyp\Inspection;

final readonly class CoreProperties
{
    public function __construct(
        public ?string $identifier,
        public ?string $version,
        public ?string $category,
        public ?string $contentType,
        public ?string $subject,
        public ?string $creator,
    ) {
    }
}
