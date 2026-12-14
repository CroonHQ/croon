<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * An absolute http or https address.
 */
final readonly class UrlType implements FieldType, TypedForSites, MakesSamples, FitsForms
{
    use IndexesAsText;

    public function name(): string
    {
        return 'url';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return 'https://example.com/' . str_replace(' ', '-', $source->words(1, 3));
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_string($value) || mb_strlen($value) > 2048 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return 'invalid';
        }

        return in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true) ? null : 'invalid';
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
