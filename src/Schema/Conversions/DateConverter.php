<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;

/**
 * Between a date and a date with time, both in UTC: a moment keeps its date
 * (losing its time unless it was midnight), and a date becomes midnight.
 */
final readonly class DateConverter implements Converter
{
    public function targets(Field $field): array
    {
        return $field->type === 'dateTime'
            ? [new ConversionTarget('dateTime', ['includeTime' => $field->settings['includeTime'] !== true])]
            : [];
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        if (! is_string($value)) {
            return ConvertedValue::cleared();
        }

        // A value already in the target's form (a retried batch) stays as it is.
        if ($to->settings['includeTime'] === true) {
            return ConvertedValue::kept(strlen($value) === 10 ? $value . 'T00:00:00Z' : $value);
        }

        $date = substr($value, 0, 10);

        if ($date === $value) {
            return ConvertedValue::kept($date);
        }

        return str_ends_with($value, 'T00:00:00Z') ? ConvertedValue::kept($date) : ConvertedValue::changed($date);
    }
}
