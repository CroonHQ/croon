<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;

/**
 * Between a link to one record and a list of records: one record becomes a
 * list of one, and a list keeps its first record. References to records of
 * models the target does not allow, or to records that no longer exist,
 * are removed.
 */
final readonly class RelationConverter implements Converter
{
    public function targets(Field $field): array
    {
        return match ($field->type) {
            'relation' => [new ConversionTarget('relations')],
            'relations' => [new ConversionTarget('relation')],
            default => [],
        };
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        $ids = array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
        $allowed = is_array($to->settings['models'] ?? null) ? $to->settings['models'] : [];
        $models = $ids === [] ? [] : $records->modelsOf($ids);
        $kept = array_values(array_filter($ids, static fn(string $id): bool => in_array($models[$id] ?? null, $allowed, true)));

        if ($kept === []) {
            return ConvertedValue::cleared();
        }

        if ($to->type === 'relations') {
            return $kept === $ids ? ConvertedValue::kept($kept) : ConvertedValue::changed($kept);
        }

        return $kept === $ids && count($ids) === 1 ? ConvertedValue::kept($kept[0]) : ConvertedValue::changed($kept[0]);
    }
}
