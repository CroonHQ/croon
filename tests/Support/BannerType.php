<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Extension\Extension;
use Croon\Extension\Registry;
use Croon\Media\AssetKind;
use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\BlockInstance;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\ReferencesAssets;
use Croon\Schema\FieldTypes\ServesRecordLink;
use Croon\Schema\ModelKind;
use Croon\Support\Lists;

/**
 * A package with a field type, `acme.banner`, whose values refer to things
 * in every way at once: a link to a record, an image, and blocks
 * (`{record, image, items}`), kept under `items` or the key its `itemsKey`
 * setting names.
 */
final readonly class BannerType implements Extension, FieldType, ContainsBlocks, ServesRecordLink, ReferencesAssets
{
    public function register(Registry $registry): void
    {
        $registry->addFieldType($this);
    }

    public function name(): string
    {
        return 'acme.banner';
    }

    public function normalizeSettings(array $settings): array
    {
        return ['records' => Lists::uniqueStrings($settings['records'] ?? null) ?? [], 'blocks' => Lists::uniqueStrings($settings['blocks'] ?? null) ?? [], 'itemsKey' => self::key($settings)];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return is_array($value) ? null : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        $items = is_array($value) && is_array($value[self::key($settings)] ?? null) ? $value[self::key($settings)] : [];

        return $this->withBlocks($value, array_values(array_map(static fn(mixed $item): array => BlockInstance::normalize(is_array($item) ? $item : []), $items)), $settings);
    }

    public function recordModels(array $settings): array
    {
        return Lists::uniqueStrings($settings['records'] ?? null) ?? [];
    }

    public function recordIds(mixed $value, array $settings): array
    {
        return is_array($value) && is_string($value['record'] ?? null) ? [$value['record']] : [];
    }

    public function linkForSite(mixed $value, callable $target, array $settings): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $record = is_string($value['record'] ?? null) ? $target($value['record']) : null;

        return ['record' => $record['slug'] ?? null] + array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    public function assetRules(array $settings): AssetRules
    {
        return new AssetRules([AssetKind::Image]);
    }

    public function assetIds(mixed $value, array $settings): array
    {
        return is_array($value) && is_string($value['image'] ?? null) ? [$value['image']] : [];
    }

    public function withAssets(mixed $value, callable $asset, array $settings): mixed
    {
        return is_array($value) && is_string($value['image'] ?? null) ? ['image' => $asset($value['image'])] + $value : $value;
    }

    public function blockModels(array $settings): array
    {
        return Lists::uniqueStrings($settings['blocks'] ?? null) ?? [];
    }

    public function blocks(mixed $value, array $settings): array
    {
        $items = is_array($value) ? $value[self::key($settings)] ?? null : null;

        return array_values(array_filter(array_map(BlockInstance::read(...), is_array($items) ? $items : [])));
    }

    public function withBlocks(mixed $value, array $blocks, array $settings): mixed
    {
        return [self::key($settings) => $blocks] + (is_array($value) ? $value : []);
    }

    public function forSite(mixed $value, array $blocks, callable $record, array $settings): mixed
    {
        return $this->withBlocks($value, $blocks, $settings);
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
        return ['acme.banner'];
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
        return [...$this->recordModels($settings), ...$this->blockModels($settings)];
    }

    public function canReference(ModelKind $kind): bool
    {
        return true;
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
        return IndexKind::None;
    }

    public function index(mixed $value, array $settings): array
    {
        return array_map(IndexValue::text(...), $this->recordIds($value, $settings));
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return null;
    }

    /**
     * @param  array<mixed>  $settings
     */
    private static function key(array $settings): string
    {
        return is_string($settings['itemsKey'] ?? null) ? $settings['itemsKey'] : 'items';
    }
}
