<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;

/**
 * Between one option and several: an option becomes a list of one, and a
 * list keeps its first option. Options the target does not offer are
 * removed, so a value may end up with none.
 */
final readonly class ChoiceConverter implements Converter
{
    public function targets(Field $field): array
    {
        return match ($field->type) {
            'select' => [new ConversionTarget('multiSelect')],
            'multiSelect' => [new ConversionTarget('select')],
            default => [],
        };
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        $values = array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
        $offered = array_column(is_array($to->settings['options'] ?? null) ? $to->settings['options'] : [], 'value');
        $kept = array_values(array_filter($values, static fn(string $option): bool => in_array($option, $offered, true)));

        if ($kept === []) {
            return ConvertedValue::cleared();
        }

        if ($to->type === 'multiSelect') {
            return $kept === $values ? ConvertedValue::kept($kept) : ConvertedValue::changed($kept);
        }

        return $kept === $values && count($values) === 1 ? ConvertedValue::kept($kept[0]) : ConvertedValue::changed($kept[0]);
    }
}
