<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Extension\Extension;
use Croon\Extension\FieldConditions;
use Croon\Extension\Registry;
use Croon\Schema\Condition;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Section;
use Croon\Schema\Validations\Validations;

/**
 * A package that interprets conditions as Pro does for `boolean`
 * controllers only: a condition shows its target while the controller is
 * one of its values, a missing value counting as false. Other controllers
 * are `field: unsupported`, values that are not booleans `values.N:
 * not_allowed`, and a translated controller of a shared field
 * `not_localized`.
 */
final readonly class BooleanConditions implements Extension, FieldConditions
{
    /**
     * The core's field types with this interpreter.
     */
    public static function fieldTypes(): FieldTypes
    {
        return new FieldTypes(FieldTypes::core()->all(), Validations::core(), [], new self());
    }

    public function register(Registry $registry): void
    {
        $registry->setFieldConditions($this);
    }

    public function check(Condition $condition, Model $model, Field|Section $target): array
    {
        $controller = $model->field($condition->field);

        if ($controller?->type !== 'boolean') {
            return ['field' => 'unsupported'];
        }

        $errors = [];

        foreach ($condition->values as $index => $value) {
            if (! is_bool($value)) {
                $errors["values.{$index}"] = 'not_allowed';
            }
        }

        if ($controller->localized && $target instanceof Field && ! $target->localized) {
            $errors[''] = 'not_localized';
        }

        return $errors;
    }

    public function shows(Condition $condition, Model $model, array $values, ?string $locale): bool
    {
        $value = $values[$condition->field] ?? null;

        if ($model->field($condition->field)?->localized === true) {
            $value = is_array($value) && $locale !== null ? $value[$locale] ?? null : null;
        }

        return in_array($value === true, $condition->values, true);
    }
}
