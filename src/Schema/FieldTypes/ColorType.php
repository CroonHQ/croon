<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * A colour in hexadecimal, `#rrggbb`, or `#rrggbbaa` with an opacity when
 * the `alpha` setting is on. Stored in lowercase, so equal colours are
 * equal text.
 */
final readonly class ColorType implements FieldType, TypedForSites, MakesSamples
{
    use IndexesAsText;

    public function name(): string
    {
        return 'color';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return sprintf('#%06x', $source->integer(0, 0xFFFFFF));
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $alpha = $reader->bool('alpha', false);
        $reader->validate(['alpha']);

        return ['alpha' => $alpha];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        $pattern = $settings['alpha'] === true ? '/^#(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/' : '/^#[0-9a-fA-F]{6}$/';

        return is_string($value) && preg_match($pattern, $value) === 1 ? null : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return is_string($value) ? strtolower($value) : $value;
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
        return [];
    }

    public function editors(array $settings): array
    {
        return ['picker'];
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
}
