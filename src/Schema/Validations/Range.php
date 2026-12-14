<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;

/**
 * A number between `min` and `max`, both optional but at least one.
 */
final readonly class Range implements Validation
{
    public function name(): string
    {
        return 'range';
    }

    /**
     * @return array{min?: int|float, max?: int|float}
     */
    public function normalize(mixed $config, FieldType $type, array $settings): array
    {
        return Bounds::read($config, 'range', static fn(mixed $value): bool => is_int($value) || is_float($value));
    }

    public function check(mixed $value, mixed $config): ?string
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_array($config)) {
            return null;
        }

        $min = $config['min'] ?? null;
        $max = $config['max'] ?? null;

        if ((is_int($min) || is_float($min)) && $value < $min) {
            return 'too_small';
        }

        return (is_int($max) || is_float($max)) && $value > $max ? 'too_large' : null;
    }
}
