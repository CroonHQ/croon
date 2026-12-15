<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

/**
 * One version of a record after a conversion of one of its fields, or of
 * a field of a block model inside the blocks it holds: the stored values
 * it rewrites, what happened to them, and one value before and after for
 * the report's examples.
 */
final readonly class ConvertedVersion
{
    /**
     * @param  array<string, mixed>  $fields  the record's stored values the conversion rewrites, by field ID; null removes one
     * @param  list<array{0: string, 1: mixed}>  $values  converted values left, each with its language ('' when not translated)
     * @param  mixed  $before  a value as stored before: the whole field, or for a block's field the one that fared worst
     * @param  mixed  $after  that value converted
     */
    public function __construct(
        public array $fields,
        public ?ValueOutcome $outcome,
        public array $values,
        public mixed $before,
        public mixed $after,
    ) {}

    /**
     * A converted field of the record itself.
     */
    public static function ofField(string $fieldId, mixed $before, ConvertedField $converted): self
    {
        $values = [];

        foreach ($converted->values as $locale => $value) {
            $values[] = [(string) $locale, $value];
        }

        return new self([$fieldId => $converted->stored], $converted->outcome, $values, $before, $converted->stored);
    }
}
