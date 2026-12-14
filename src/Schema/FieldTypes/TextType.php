<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * A single line of text, such as a title or a slug, of at most 10,000
 * characters. Shorter limits are a `length` validation.
 */
final readonly class TextType implements FieldType, TypedForSites, MakesSamples, NamesCopies, FitsForms
{
    use IndexesAsText;

    public const int MAXIMUM_LENGTH = 10_000;

    public function name(): string
    {
        return 'text';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return SampleLength::fit(ucfirst($source->words(2, 5)), $field);
    }

    /**
     * `About (copy)`, then `About (copy 2)`.
     */
    public function copyOf(mixed $value, int $number): mixed
    {
        return (is_string($value) ? $value : '') . ($number === 1 ? ' (copy)' : " (copy {$number})");
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_string($value) || strpbrk($value, "\r\n") !== false) {
            return 'invalid';
        }

        return mb_strlen($value) > self::MAXIMUM_LENGTH ? 'too_long' : null;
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
        return ['unique', 'length', 'pattern', 'values'];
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
