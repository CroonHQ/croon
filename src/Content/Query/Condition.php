<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Database\Connection;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\Model;
use Croon\Support\TextFold;
use Croon\Validation\ValidationFailed;

/**
 * One filter on a field's indexed values. A record matches when any of its
 * values for the field matches, so `eq` on a list field means "contains"
 * and `between` needs one value within both bounds. `contains` finds text
 * anywhere in a value without case or accents, as title searches do.
 */
final readonly class Condition implements Filter
{
    /**
     * @param  list<IndexValue>  $values  one value, several for `in`, two for `between`, none for `exists`
     */
    public function __construct(
        public string $fieldId,
        public string $locale,
        public bool $numeric,
        public Operator $operator,
        public array $values,
        public bool $exists = true,
    ) {}

    /**
     * The conditions a request names, as decoded from the Content API's
     * `filter` (`filter[price][gte]=10`) or given to `records.list`: by the
     * API name of a field of `$model` whose values are indexed, one value
     * meaning `eq`, or one operator with its text value (`in` and
     * `between` comma-separated, `exists` `true` or `false`). Translated
     * fields compare in `$locale`. The Content API and the panel's record
     * list read them the same way.
     *
     * @param  array<array-key, mixed>  $filters
     * @return list<self>
     *
     * @throws ValidationFailed `filter.{name}`: `unknown` for a name that is
     *                          no field, `invalid` for anything else that does not filter
     */
    public static function parse(array $filters, Model $model, FieldTypes $types, string $locale): array
    {
        $byApiKey = array_column($model->fields, null, 'apiKey');
        $conditions = [];
        $errors = [];

        foreach ($filters as $name => $filter) {
            $field = $byApiKey[(string) $name] ?? null;
            $condition = $field === null ? null : self::of($field, $filter, $field->localized ? $locale : '', $types);

            if ($condition === null) {
                $errors["filter.{$name}"] = $field === null ? 'unknown' : 'invalid';
            } else {
                $conditions[] = $condition;
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $conditions;
    }

    public function where(Connection $connection, string $alias, string $key, array &$parameters): string
    {
        $parameters["{$key}f"] = $this->fieldId;
        $parameters["{$key}l"] = $this->locale;
        $match = 'SELECT 1 FROM ' . $connection->table('record_values') . ' v'
            . " WHERE v.record_id = {$alias}.id AND v.version = :version AND v.field_id = :{$key}f AND v.locale = :{$key}l";

        if ($this->operator === Operator::Exists) {
            return ($this->exists ? '' : 'NOT ') . "EXISTS ({$match})";
        }

        $column = $this->numeric ? 'v.number_value' : 'v.text_value';
        $values = array_map(static fn(IndexValue $value): float|string|null => $value->number ?? $value->text, $this->values);

        if ($this->operator === Operator::In) {
            $names = [];

            foreach ($values as $index => $value) {
                $parameters["{$key}v_{$index}"] = $value;
                $names[] = ":{$key}v_{$index}";
            }

            return "EXISTS ({$match} AND {$column} IN (" . implode(', ', $names) . '))';
        }

        if ($this->operator === Operator::Between) {
            $parameters["{$key}from"] = $values[0] ?? null;
            $parameters["{$key}to"] = $values[1] ?? null;

            return "EXISTS ({$match} AND {$column} >= :{$key}from AND {$column} <= :{$key}to)";
        }

        if ($this->operator === Operator::Contains) {
            $parameters["{$key}v"] = (new TextFold())->containsPattern((string) ($values[0] ?? ''));

            return "EXISTS ({$match} AND " . $connection->folded('v.text_value') . " LIKE :{$key}v ESCAPE '!')";
        }

        $parameters["{$key}v"] = $values[0] ?? null;

        return $this->operator === Operator::NotEqual
            ? "NOT EXISTS ({$match} AND {$column} = :{$key}v)"
            : "EXISTS ({$match} AND {$column} {$this->operator->sql()} :{$key}v)";
    }

    /**
     * The condition one filter asks for on `$field`, or null when it does
     * not filter: a field without indexed values, an unknown operator,
     * `contains` on numbers, or a value its type cannot compare.
     */
    private static function of(Field $field, mixed $filter, string $locale, FieldTypes $types): ?self
    {
        $type = $types->find($field->type);

        if ($type === null || $type->indexKind() === IndexKind::None) {
            return null;
        }

        if (is_string($filter)) {
            $filter = ['eq' => $filter];
        }

        if (! is_array($filter) || count($filter) !== 1) {
            return null;
        }

        $operator = Operator::tryFrom((string) array_key_first($filter));
        $raw = reset($filter);
        $numeric = $type->indexKind() === IndexKind::Number;

        if ($operator === null || ! is_string($raw) || ($operator === Operator::Contains && $numeric)) {
            return null;
        }

        if ($operator === Operator::Exists) {
            return in_array($raw, ['true', 'false'], true)
                ? new self($field->id, $locale, $numeric, $operator, [], $raw === 'true')
                : null;
        }

        $items = $operator->arity() === 1 ? [$raw] : explode(',', $raw);

        if ($operator->arity() !== null && count($items) !== $operator->arity()) {
            return null;
        }

        $values = [];

        foreach ($items as $item) {
            // `contains` finds any text, which need not be a whole value.
            $value = match (true) {
                $item === '' => null,
                $operator === Operator::Contains => IndexValue::text($item),
                default => $type->indexQuery($item, $field->settings),
            };

            if ($value === null) {
                return null;
            }

            $values[] = $value;
        }

        return new self($field->id, $locale, $numeric, $operator, $values);
    }
}
