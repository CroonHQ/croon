<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * An email address.
 */
final readonly class EmailType implements FieldType, TypedForSites, MakesSamples, FitsForms
{
    use IndexesAsText;

    public function name(): string
    {
        return 'email';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return str_replace(' ', '.', $source->words(1, 2)) . '@example.com';
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return is_string($value) && mb_strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            ? null
            : 'invalid';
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
        return ['unique'];
    }

    public function editors(array $settings): array
    {
        return ['input'];
    }

    public function canBeTitle(): bool
    {
        return true;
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

    public function fitsForms(array $settings): bool
    {
        return true;
    }
}
