<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Database\Connection;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\Model;

/**
 * Enforces the `unique` validation: no two records of a model hold the same
 * value in a unique field, per language for translated fields. A value is
 * compared with both versions of every other record, the draft and the
 * published one, so a site never serves two records with the same value.
 * Records are found through the value index, which holds both versions, and
 * then compared exactly, so the comparison is case-sensitive and long texts
 * cut in the index still differ.
 *
 * Saves are not locked against each other and the database has no unique
 * constraint: two saves at the same moment can still store the same value.
 */
final readonly class UniqueValues
{
    public function __construct(
        private Connection $connection,
        private RecordRepository $records,
        private FieldTypes $types,
    ) {}

    /**
     * Values of unique fields that another record of the model already holds.
     * With `$apiKeys`, only those fields are looked at.
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  list<string>|null  $apiKeys
     * @return array<string, string> `apiName` or `apiName.locale` => `not_unique`
     */
    public function clashes(Model $model, array $values, ?string $recordId, ?array $apiKeys = null): array
    {
        $errors = [];

        foreach ($model->fields as $field) {
            if (
                ! $field->hasValidation('unique') || ! array_key_exists($field->id, $values)
                || ($apiKeys !== null && ! in_array($field->apiKey, $apiKeys, true))
            ) {
                continue;
            }

            $perLocale = $field->localized && is_array($values[$field->id]) ? $values[$field->id] : ['' => $values[$field->id]];

            foreach ($perLocale as $locale => $value) {
                if ($this->heldElsewhere($model, $field, (string) $locale, $value, $recordId)) {
                    $errors[$locale === '' ? $field->apiKey : "{$field->apiKey}.{$locale}"] = 'not_unique';
                }
            }
        }

        return $errors;
    }

    /**
     * Whether two records of the model hold the same value in `$field`, in
     * either version, which makes turning `unique` on impossible until one
     * of them changes.
     */
    public function hasDuplicates(Model $model, Field $field): bool
    {
        $column = $this->column($field);

        if ($column === null) {
            return false;
        }

        $groups = $this->connection->fetchAll(
            "SELECT v.locale, v.{$column} AS indexed FROM {$this->connection->table('record_values')} v"
            . " INNER JOIN {$this->connection->table('records')} r ON r.id = v.record_id"
            . ' WHERE r.model_id = :model AND v.field_id = :field'
            . " GROUP BY v.locale, v.{$column} HAVING COUNT(DISTINCT v.record_id) > 1",
            ['model' => $model->id, 'field' => $field->id],
        );

        foreach ($groups as $group) {
            $locale = is_string($group['locale']) ? $group['locale'] : '';
            $seen = [];

            foreach ($this->candidates($model, $field, $locale, $group['indexed'], null) as $record) {
                $values = self::valuesIn($field, $record, $locale);

                foreach ($seen as $others) {
                    foreach ($values as $value) {
                        foreach ($others as $other) {
                            if (self::same($value, $other)) {
                                return true;
                            }
                        }
                    }
                }

                $seen[] = $values;
            }
        }

        return false;
    }

    /**
     * Whether a record of the model holds `$value` in `$field`, in either
     * version: in `$locale` for a translated field, `''` for one every
     * language shares.
     */
    public function held(Model $model, Field $field, string $locale, mixed $value): bool
    {
        return $this->heldElsewhere($model, $field, $locale, $value, null);
    }

    private function heldElsewhere(Model $model, Field $field, string $locale, mixed $value, ?string $recordId): bool
    {
        $indexed = $this->types->find($field->type)?->index($value, $field->settings)[0] ?? null;

        if ($indexed === null) {
            return false;
        }

        foreach ($this->candidates($model, $field, $locale, $indexed->text ?? $indexed->number, $recordId) as $record) {
            foreach (self::valuesIn($field, $record, $locale) as $other) {
                if (self::same($other, $value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Records of the model, except `$exceptId`, whose indexed value of
     * `$field` in `$locale`, in either version, equals `$indexed`.
     *
     * @return list<Record>
     */
    private function candidates(Model $model, Field $field, string $locale, mixed $indexed, ?string $exceptId): array
    {
        $column = $this->column($field);

        if ($column === null || ! is_scalar($indexed)) {
            return [];
        }

        $rows = $this->connection->fetchAll(
            "SELECT DISTINCT v.record_id FROM {$this->connection->table('record_values')} v"
            . " INNER JOIN {$this->connection->table('records')} r ON r.id = v.record_id"
            . ' WHERE r.model_id = :model AND v.field_id = :field AND v.locale = :locale'
            . " AND v.{$column} = :indexed AND v.record_id <> :record",
            [
                'model' => $model->id,
                'field' => $field->id,
                'locale' => $locale,
                'indexed' => $indexed,
                'record' => $exceptId ?? '',
            ],
        );
        $ids = array_values(array_filter(array_column($rows, 'record_id'), is_string(...)));

        return array_values($this->records->findMany($ids));
    }

    /**
     * Index column holding the field's values, or null for types whose values
     * are not indexed and so cannot be unique.
     */
    private function column(Field $field): ?string
    {
        return match ($this->types->find($field->type)?->indexKind()) {
            IndexKind::Text => 'text_value',
            IndexKind::Number => 'number_value',
            default => null,
        };
    }

    /**
     * The values of `$field` in `$locale` that a record holds, in its draft
     * and in its published version.
     *
     * @return list<mixed>
     */
    private static function valuesIn(Field $field, Record $record, string $locale): array
    {
        $values = [];

        foreach (Version::cases() as $version) {
            $value = $record->values($version)[$field->id] ?? null;
            $value = $field->localized ? (is_array($value) ? $value[$locale] ?? null : null) : $value;

            if ($value !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Numbers are equal whether stored as whole or decimal (`3` and `3.0`);
     * anything else must be identical.
     */
    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }
}
