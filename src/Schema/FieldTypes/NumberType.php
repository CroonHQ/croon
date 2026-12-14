<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * A number, optionally whole. Bounds are a `range` validation.
 */
final readonly class NumberType implements FieldType, TypedForSites, MakesSamples, FitsForms
{
    public function name(): string
    {
        return 'number';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'number';
    }

    /**
     * A number within the field's `range`, or from 0 to 1,000 without
     * one; with two decimals unless the field takes whole numbers.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $range = is_array($field->validations['range'] ?? null) ? $field->validations['range'] : [];
        $min = $range['min'] ?? null;
        $max = $range['max'] ?? null;
        $low = is_int($min) || is_float($min) ? $min : (is_int($max) || is_float($max) ? $max - 1000 : 0);
        $high = is_int($max) || is_float($max) ? $max : $low + 1000;

        if ($field->settings['integer'] === true) {
            $first = (int) ceil($low);
            $last = (int) floor($high);

            return $first > $last ? null : $source->integer($first, $last);
        }

        return max($low, min($high, round($low + ($high - $low) * $source->integer(0, 1000) / 1000, 2)));
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $integer = $reader->bool('integer', false);
        $reader->validate(['integer']);

        return ['integer' => $integer];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return (! is_int($value) && ! is_float($value)) || ($settings['integer'] === true && ! is_int($value)) ? 'invalid' : null;
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $value;
    }

    public function fixedSettings(): array
    {
        return [];
    }

    public function acceptsDefault(): bool
    {
        return true;
    }

    public function validations(): array
    {
        return ['unique', 'range'];
    }

    public function editors(array $settings): array
    {
        return ['input'];
    }

    public function canBeTitle(): bool
    {
        return false;
    }

    public function canBeListColumn(): bool
    {
        return true;
    }

    public function referencedModels(array $settings): array
    {
        return [];
    }

    public function canReference(ModelKind $kind): bool
    {
        return false;
    }

    public function referencedFields(array $settings): array
    {
        return [];
    }

    public function canReferenceField(string $type): bool
    {
        return false;
    }

    public function indexKind(): IndexKind
    {
        return IndexKind::Number;
    }

    public function index(mixed $value, array $settings): array
    {
        return is_int($value) || is_float($value) ? [IndexValue::number($value)] : [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return is_numeric($value) ? IndexValue::number((float) $value) : null;
    }

    public function fitsForms(array $settings): bool
    {
        return true;
    }
}
