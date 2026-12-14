<?php

declare(strict_types=1);

namespace Acme\Icons;

use Croon\Schema\FieldTypes\DeclaresSiteTypes;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\SiteTypeNames;
use Croon\Schema\ModelKind;

/**
 * `icons.icon`: a field whose value is one icon of the set, kept with its
 * markup (`{ name, svg }`), so the Content API serves sites what they draw
 * and a later change to the set never changes a published page. Records
 * can be filtered and sorted by the icon's name.
 */
final readonly class IconType implements FieldType, DeclaresSiteTypes
{
    public function name(): string
    {
        return 'icons.icon';
    }

    public function normalizeSettings(array $settings): array
    {
        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_array($value) || array_keys($value) !== ['name', 'svg'] || ! is_string($value['name']) || ! is_string($value['svg'])) {
            return 'invalid';
        }

        if (preg_match(Icons::NAME, $value['name']) !== 1) {
            return 'invalid';
        }

        return Svg::problem($value['svg']);
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return is_array($value) && is_string($value['svg'] ?? null)
            ? ['name' => $value['name'] ?? null, 'svg' => trim($value['svg'])]
            : $value;
    }

    public function fixedSettings(): array
    {
        return [];
    }

    public function acceptsDefault(): bool
    {
        return false;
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
        return false;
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
        return IndexKind::Text;
    }

    public function index(mixed $value, array $settings): array
    {
        return is_array($value) && is_string($value['name'] ?? null) ? [IndexValue::text($value['name'])] : [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return preg_match(Icons::NAME, $value) === 1 ? IndexValue::text($value) : null;
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'IconsIcon';
    }

    public function siteDeclarations(): string
    {
        return "/** An icon of the site's set: its name and its SVG markup, to set inline. */\n"
            . 'export interface IconsIcon { name: string; svg: string }';
    }
}
