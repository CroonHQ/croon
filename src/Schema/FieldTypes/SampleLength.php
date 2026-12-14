<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;

/**
 * Makes a sample text as long as a field's `length` validation asks, so
 * sample values of text fields pass it.
 */
final class SampleLength
{
    /**
     * `$text` cut to the field's maximum length, or repeated up to its
     * minimum. `$reserve` leaves that many characters of the maximum for
     * what is put around the text later, such as HTML tags.
     */
    public static function fit(string $text, Field $field, int $reserve = 0): string
    {
        [$min, $max] = self::bounds($field);
        $max = $max === null ? null : max(0, $max - $reserve);

        while ($text !== '' && mb_strlen($text) < $min) {
            $text .= ' ' . $text;
        }

        return $max !== null && mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)) : $text;
    }

    /**
     * The field's `length` validation: its minimum (0 without one) and
     * its maximum (null without one).
     *
     * @return array{0: int, 1: int|null}
     */
    public static function bounds(Field $field): array
    {
        $length = $field->validations['length'] ?? null;
        $min = is_array($length) && is_int($length['min'] ?? null) ? $length['min'] : 0;
        $max = is_array($length) && is_int($length['max'] ?? null) ? $length['max'] : null;

        return [$min, $max];
    }
}
