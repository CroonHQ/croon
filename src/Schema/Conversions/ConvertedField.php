<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

/**
 * The stored value of a field in one version of a record after conversion:
 * one value, or one per language. `outcome` is the worst outcome of its
 * values, or null when the field had no value.
 */
final readonly class ConvertedField
{
    /**
     * @param  array<string, mixed>  $values  converted values left, by language ('' when not translated)
     */
    public function __construct(
        public mixed $stored,
        public ?ValueOutcome $outcome,
        public array $values,
    ) {}
}
