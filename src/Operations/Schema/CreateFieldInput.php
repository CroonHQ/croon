<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Schema\Field;

/**
 * Validated input of `fields.create`.
 */
final readonly class CreateFieldInput
{
    public function __construct(
        public string $modelId,
        public Field $field,
        public ?int $position,
        public ?string $section = null,
    ) {}
}
