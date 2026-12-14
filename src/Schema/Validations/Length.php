<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;

/**
 * Text between `min` and `max` characters, both optional but at least one.
 */
final readonly class Length implements Validation
{
    public const int MAXIMUM = 1_000_000;

    public function name(): string
    {
        return 'length';
    }

    /**
     * @return array{min?: int|float, max?: int|float} whole numbers, as `Bounds` checked
     */
    public function normalize(mixed $config, FieldType $type, array $settings): array
    {
        return Bounds::read($config, 'length', static fn(mixed $value): bool => is_int($value) && $value >= 0 && $value <= self::MAXIMUM);
    }

    public function check(mixed $value, mixed $config): ?string
    {
        if (! is_string($value) || ! is_array($config)) {
            return null;
        }

        $length = mb_strlen($value);

        if (is_int($config['min'] ?? null) && $length < $config['min']) {
            return 'too_short';
        }

        return is_int($config['max'] ?? null) && $length > $config['max'] ? 'too_long' : null;
    }
}
