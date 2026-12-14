<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * What to call a record in lists, as the panel does (`recordTitle`): the
 * draft value of the model's title field, or else of its first text field
 * with a value, in the primary language, or in the record's first language
 * when it is not written in the primary one.
 */
final class RecordTitle
{
    /**
     * The language a record is listed in.
     */
    public static function locale(Record $record, Schema $schema): string
    {
        return RecordLocales::fallback($record->draftLocales, $schema) ?? RecordLocales::codes($record->draftLocales, $schema)[0];
    }

    /**
     * The title, or an empty string when the record has none.
     */
    public static function of(Record $record, Model $model, Schema $schema): string
    {
        $candidates = $model->titleField === null
            ? array_filter($model->fields, static fn(Field $field): bool => $field->type === 'text')
            : array_filter($model->fields, static fn(Field $field): bool => $field->id === $model->titleField);

        foreach ($candidates as $field) {
            $value = $record->draft[$field->id] ?? null;

            if ($field->localized) {
                $value = is_array($value) ? $value[self::locale($record, $schema)] ?? null : null;
            }

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }
}
