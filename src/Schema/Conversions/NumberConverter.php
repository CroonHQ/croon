<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;

/**
 * Between whole and decimal numbers: a whole number is a decimal as it is,
 * and a decimal is rounded to the nearest whole number, halves away from
 * zero (2.5 becomes 3, -2.5 becomes -3). Numbers too large for a whole
 * number are cleared.
 */
final readonly class NumberConverter implements Converter
{
    public function targets(Field $field): array
    {
        return $field->type === 'number'
            ? [new ConversionTarget('number', ['integer' => $field->settings['integer'] !== true])]
            : [];
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        if (is_int($value) || $to->settings['integer'] !== true) {
            return is_int($value) || is_float($value) ? ConvertedValue::kept($value) : ConvertedValue::cleared();
        }

        if (! is_float($value) || ! is_finite($value)) {
            return ConvertedValue::cleared();
        }

        $rounded = round($value, 0, PHP_ROUND_HALF_UP);

        if ($rounded >= (float) PHP_INT_MAX || $rounded <= (float) PHP_INT_MIN) {
            return ConvertedValue::cleared();
        }

        return $rounded === $value ? ConvertedValue::kept((int) $rounded) : ConvertedValue::changed((int) $rounded);
    }
}
