<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * One value as the content index stores it: text (cut to 191 characters,
 * enough to filter and sort) or a number. Dates are text in ISO 8601, which
 * sorts chronologically.
 */
final readonly class IndexValue
{
    public const int TEXT_LENGTH = 191;

    private function __construct(
        public ?string $text,
        public ?float $number,
    ) {}

    public static function text(string $value): self
    {
        return new self(mb_substr($value, 0, self::TEXT_LENGTH), null);
    }

    public static function number(int|float $value): self
    {
        return new self(null, (float) $value);
    }
}
