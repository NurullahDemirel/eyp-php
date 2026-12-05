<?php

declare(strict_types=1);

namespace Eyp\Inspection;

final readonly class InspectionResult
{
    /** @param list<Component> $components */
    public function __construct(
        public ?CoreProperties $core,
        public array $components,
    ) {
    }

    /** @return list<Component> */
    public function componentsOf(string $kind): array
    {
        return array_values(array_filter(
            $this->components,
            static fn (Component $component): bool => $component->kind === $kind,
        ));
    }
}
