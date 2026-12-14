<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Extension\FieldConditions;
use Croon\Schema\Condition;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;

/**
 * Which fields a record's or block's values hide, as the registered
 * interpreter of conditions (`FieldConditions`) works them out: a field
 * is hidden when its own condition, or that of the group holding it,
 * does not show it, or when the field either condition names is hidden
 * itself. A hidden field is not required, its validations are not
 * checked, and sites read it as empty; its value stays stored. Without
 * an interpreter no field is ever hidden. A condition whose controlling
 * field has a type no loaded package provides (with `$types`) is not
 * asked about: it shows what it controls, as that field is locked.
 */
final readonly class HiddenFields
{
    public function __construct(
        private ?FieldConditions $conditions,
        private ?FieldTypes $types = null,
    ) {}

    /**
     * Whether values can hide any field of `$model`: an interpreter is
     * registered and a field or group of the model has a condition.
     */
    public function canHide(Model $model): bool
    {
        return $this->conditions !== null && $model->hasConditions();
    }

    /**
     * Whether `$field` of `$model` may be hidden by values: an interpreter
     * is registered, and the field or its group has a condition.
     */
    public function mayHide(Model $model, Field $field): bool
    {
        return $this->conditions !== null && ($field->condition !== null || $model->layout->groupOf($field->id)?->condition !== null);
    }

    /**
     * The IDs of the fields of `$model` that `$values` (stored values, keyed
     * by field ID) hide, in field order. Translated fields are worked out
     * in `$locale`, shared ones once for every language; with a null
     * `$locale`, all of them are worked out as shared, as in blocks.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function of(Model $model, array $values, ?string $locale): array
    {
        if (! $this->canHide($model)) {
            return [];
        }

        $known = [];
        $hidden = [];

        foreach ($model->fields as $field) {
            if ($this->isHidden($model, $field->id, $values, $locale, $known, [])) {
                $hidden[] = $field->id;
            }
        }

        return $hidden;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, bool>  $known  what was already worked out, by field ID
     * @param  array<string, true>  $path  the fields being worked out; a schema never lets them loop
     */
    private function isHidden(Model $model, string $fieldId, array $values, ?string $locale, array &$known, array $path): bool
    {
        $field = $model->field($fieldId);

        if ($field === null || isset($path[$fieldId]) || $this->conditions === null) {
            return false;
        }

        if (array_key_exists($fieldId, $known)) {
            return $known[$fieldId];
        }

        $conditions = array_filter([$field->condition, $model->layout->groupOf($fieldId)?->condition], static fn(?Condition $condition): bool => $condition !== null);
        $hidden = false;

        foreach ($conditions as $condition) {
            $controller = $model->field($condition->field);

            // A locked controller decides nothing.
            if ($controller !== null && $this->types !== null && ! $this->types->provides($controller)) {
                continue;
            }

            $hidden = $hidden
                || $this->isHidden($model, $condition->field, $values, $locale, $known, $path + [$fieldId => true])
                || ! $this->conditions->shows($condition, $model, $values, $field->localized ? $locale : null);
        }

        return $known[$fieldId] = $hidden;
    }
}
