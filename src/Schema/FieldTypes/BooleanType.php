<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * Yes or no, such as "featured": no until someone says yes, so it is never
 * required and a field without a default starts at no.
 */
final readonly class BooleanType implements FieldType, AlwaysAnswered, TypedForSites, MakesSamples, FitsForms
{
    public function name(): string
    {
        return 'boolean';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'boolean';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return $source->integer(0, 1) === 1;
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return is_bool($value) ? null : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $value;
    }

    public function fixedSettings(): array
    {
        return [];
    }

    public function startingValue(array $settings): bool
    {
        return false;
    }

    public function acceptsDefault(): bool
    {
        return true;
    }

    public function validations(): array
    {
        return ['accepted'];
    }

    public function editors(array $settings): array
    {
        return ['switch', 'checkbox'];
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
        return is_bool($value) ? [IndexValue::number($value ? 1 : 0)] : [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return match ($value) {
            'true' => IndexValue::number(1),
            'false' => IndexValue::number(0),
            default => null,
        };
    }

    public function fitsForms(array $settings): bool
    {
        return true;
    }
}
