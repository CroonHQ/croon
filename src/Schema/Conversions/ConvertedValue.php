<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

/**
 * A value after conversion and what happened to it. A cleared value is null.
 */
final readonly class ConvertedValue
{
    private function __construct(
        public mixed $value,
        public ValueOutcome $outcome,
    ) {}

    public static function kept(mixed $value): self
    {
        return new self($value, ValueOutcome::Kept);
    }

    public static function changed(mixed $value): self
    {
        return new self($value, ValueOutcome::Changed);
    }

    public static function cleared(): self
    {
        return new self(null, ValueOutcome::Cleared);
    }

    /**
     * Kept when the value came through as it was, changed otherwise; cleared
     * when nothing is left.
     */
    public static function compared(mixed $original, mixed $value): self
    {
        if ($value === null || $value === '' || $value === []) {
            return self::cleared();
        }

        return $value === $original ? self::kept($value) : self::changed($value);
    }
}
