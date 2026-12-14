<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Content\Version;
use Croon\Database\Connection;
use Croon\Schema\DefaultOrder;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\Model;
use Croon\Validation\ValidationFailed;
use InvalidArgumentException;

/**
 * One sort key: a field's indexed value, a record date (`createdAt`,
 * `updatedAt`, `publishedAt`, `firstPublishedAt`), or the place editors
 * gave the record in a model with a manual order (`position`), as a
 * request asks for it or as a model's default order says. Text compares as people read it, without
 * case or accents (`alfa`, `Bravo`, `Èxit`, `zeta`), then by its exact
 * characters, so equal folded values keep a stable order. Records without
 * a value come first in ascending order and last in descending order,
 * except in a default order, where they always come last.
 */
final readonly class Sort
{
    public const array DATES = ['createdAt' => 'created_at', 'updatedAt' => 'updated_at', 'publishedAt' => 'published_at', 'firstPublishedAt' => 'first_published_at'];

    /** The name of the manual order in a request's `sort`. */
    public const string POSITION = 'position';

    /**
     * @param  string|null  $column  a column of the record's row, for dates and positions
     */
    private function __construct(
        public ?string $fieldId,
        public ?string $locale,
        public bool $numeric,
        public ?string $column,
        public bool $descending,
        public bool $emptyLast = false,
    ) {}

    public static function field(string $fieldId, string $locale, bool $numeric, bool $descending, bool $emptyLast = false): self
    {
        return new self($fieldId, $locale, $numeric, null, $descending, $emptyLast);
    }

    public static function date(string $name, bool $descending): self
    {
        return new self(null, null, false, self::DATES[$name] ?? throw new InvalidArgumentException("Unknown date {$name}."), $descending);
    }

    /**
     * The manual order: the place editors gave each record (`records.move`).
     */
    public static function position(bool $descending = false): self
    {
        return new self(null, null, false, 'position', $descending);
    }

    /**
     * The sort keys a request names, in order, as one comma-separated text
     * (`-publishedAt,title`): fields of `$model` by API name, whose values
     * are indexed; dates; and `position` in a model with a manual order;
     * `-` before a name sorts descending. Translated fields compare in
     * `$locale`. The Content API's `sort` and `records.list`'s read it the
     * same way. None for null or an empty text.
     *
     * @return list<self>
     *
     * @throws ValidationFailed `sort: invalid` when a name sorts nothing
     */
    public static function parse(?string $value, Model $model, FieldTypes $types, string $locale): array
    {
        $names = array_filter(array_map(trim(...), explode(',', $value ?? '')), static fn(string $name): bool => $name !== '');
        $byApiKey = array_column($model->fields, null, 'apiKey');
        $sorts = [];

        foreach ($names as $key) {
            $descending = str_starts_with($key, '-');
            $name = ltrim($key, '-');
            $field = $byApiKey[$name] ?? null;
            $kind = $field === null ? null : $types->find($field->type)?->indexKind();

            if (isset(self::DATES[$name])) {
                $sorts[] = self::date($name, $descending);
            } elseif ($name === self::POSITION && $model->defaultOrder?->isManual() === true) {
                $sorts[] = self::position($descending);
            } elseif ($field !== null && $kind !== null && $kind !== IndexKind::None) {
                $sorts[] = self::field($field->id, $field->localized ? $locale : '', $kind === IndexKind::Number, $descending);
            } else {
                throw new ValidationFailed(['sort' => 'invalid']);
            }
        }

        return $sorts;
    }

    /**
     * The sort key of a model's default order, translated fields compared
     * in `$locale`: the manual order, its last change, its title (the
     * model's title field, or else its first field that can be one), or a
     * field. Null when the model has no default order, or no field to sort
     * by.
     */
    public static function byDefault(Model $model, FieldTypes $types, string $locale): ?self
    {
        $order = $model->defaultOrder;

        if ($order === null) {
            return null;
        }

        if ($order->isManual()) {
            return self::position();
        }

        if ($order->by === DefaultOrder::UPDATED) {
            return self::date('updatedAt', $order->descending);
        }

        $field = $order->by === DefaultOrder::TITLE ? self::titleField($model, $types) : $model->field($order->by);
        $kind = $field === null ? null : $types->find($field->type)?->indexKind();

        if ($field === null || $kind === null || $kind === IndexKind::None) {
            return null;
        }

        // A default order lists records without a value (say, untranslated in that language) last.
        return self::field($field->id, $field->localized ? $locale : '', $kind === IndexKind::Number, $order->descending, emptyLast: true);
    }

    /**
     * The `ORDER BY` terms of the key for a record aliased `$alias`, adding
     * the parameters they need; field values come from the value index in
     * the version given as the `:version` parameter, which the caller sets.
     * Text compares folded (see `Connection::folded()`), then exactly.
     * In the manual order, records in the same position (created at the
     * same moment) come newest first, as `RecordRepository::move()` counts
     * them, so the panel, sites, and moves agree. `updatedAt` is when
     * `$version` last changed: saving a draft never moves a published record.
     * The terms repeat placeholders; `Connection` gives each use its own
     * name before preparing, as MySQL's native prepares require.
     *
     * @param  array<string, scalar|null>  $parameters
     * @return list<string>
     */
    public function orderBy(Connection $connection, string $alias, string $key, array &$parameters, Version $version = Version::Draft): array
    {
        $direction = $this->descending ? ' DESC' : ' ASC';

        if ($this->column === 'position') {
            return ["{$alias}.position{$direction}", "{$alias}.id" . ($this->descending ? ' ASC' : ' DESC')];
        }

        if ($this->column !== null) {
            $column = $this->column === self::DATES['updatedAt'] && $version === Version::Published ? 'published_updated_at' : $this->column;

            return ["{$alias}.{$column}{$direction}"];
        }

        $parameters["{$key}f"] = $this->fieldId;
        $parameters["{$key}l"] = $this->locale;
        $value = fn(string $column): string => "(SELECT MIN({$column}) FROM " . $connection->table('record_values') . ' v'
            . " WHERE v.record_id = {$alias}.id AND v.version = :version AND v.field_id = :{$key}f AND v.locale = :{$key}l)";
        $keys = $this->numeric
            ? [$value('v.number_value')]
            : [$value($connection->folded('v.text_value')), $value('v.text_value' . $connection->binaryCollation())];
        $terms = array_map(static fn(string $expression): string => $expression . $direction, $keys);

        return $this->emptyLast ? ["{$keys[0]} IS NULL", ...$terms] : $terms;
    }

    private static function titleField(Model $model, FieldTypes $types): ?Field
    {
        if ($model->titleField !== null) {
            return $model->field($model->titleField);
        }

        foreach ($model->fields as $field) {
            if ($types->find($field->type)?->canBeTitle() === true) {
                return $field;
            }
        }

        return null;
    }
}
