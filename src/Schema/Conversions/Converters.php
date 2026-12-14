<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;

/**
 * Catalog of the conversions an installation offers between field types,
 * asked in the order they were registered.
 * A field can become every target its converters list for it, and nothing
 * else: the core never guesses how to rewrite values.
 */
final readonly class Converters
{
    /**
     * @param  list<Converter>  $converters
     */
    public function __construct(private array $converters) {}

    /**
     * The converters Croon ships with.
     */
    public static function core(FieldTypes $types): self
    {
        return new self([
            new TextConverter($types),
            new SlugConverter(),
            new LongTextConverter(),
            new ChoiceConverter(),
            new RelationConverter(),
            new DateConverter(),
            new NumberConverter(),
        ]);
    }

    /**
     * @return list<Converter>
     */
    public function all(): array
    {
        return $this->converters;
    }

    /**
     * Every type `$field` can be converted to.
     *
     * @return list<ConversionTarget>
     */
    public function targets(Field $field): array
    {
        return array_merge(...array_map(static fn(Converter $converter): array => $converter->targets($field), $this->converters));
    }

    /**
     * The converter that turns `$field` into a field of `$type` with these
     * normalized settings, or null when no conversion is offered.
     *
     * @param  array<string, mixed>  $settings
     */
    public function find(Field $field, string $type, array $settings): ?Converter
    {
        foreach ($this->converters as $converter) {
            foreach ($converter->targets($field) as $target) {
                if ($target->matches($type, $settings)) {
                    return $converter;
                }
            }
        }

        return null;
    }
}
