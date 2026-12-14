<?php

declare(strict_types=1);

namespace Croon\Install;

/**
 * Result of one server check. A required check blocks the installation; a
 * recommended one only warns.
 */
final readonly class Requirement
{
    public function __construct(
        public string $id,
        public bool $passed,
        public bool $required,
        public string $value = '',
    ) {}

    /**
     * @return array{id: string, passed: bool, required: bool, value: string}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'passed' => $this->passed, 'required' => $this->required, 'value' => $this->value];
    }
}
