<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Media\AssetKind;
use Croon\Media\SvgSanitizer;
use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use Croon\Seo\SeoValue;

/**
 * What a record's page says to search engines and sharing cards (`seo`):
 * a title, a description, an image of the media library, whether to keep
 * the page out of search results, a canonical address, and the kind of
 * X card (see `Croon\Seo\SeoValue`), usually translated. Settings:
 * `titleLimit` (70 by default) and `descriptionLimit` (160), the lengths
 * the panel warns above, since search engines cut longer texts; the
 * server only refuses texts over 300 and 1,000 characters. The image is
 * an asset reference like a media field's, so it is checked, counted
 * where the asset is used, and served as an asset. Not filterable.
 */
final readonly class SeoType implements FieldType, ReferencesAssets, DescribesPage, TypedForSites, MakesSamples
{
    /** Media types a sharing image cannot be: social networks do not show SVG. */
    public const array REFUSED_IMAGE_TYPES = [SvgSanitizer::MIME];

    public const int DEFAULT_TITLE_LIMIT = 70;

    public const int DEFAULT_DESCRIPTION_LIMIT = 160;

    /** The shape of a sample sharing image: 1200 by 630, as social networks show one. */
    private const string SHARING_RATIO = '40:21';

    public function name(): string
    {
        return 'seo';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'Seo';
    }

    /**
     * A title and a description within the field's limits, and a sample
     * sharing image of the shape social networks show (1200 by 630).
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $limit = is_int($field->settings['titleLimit'] ?? null) ? $field->settings['titleLimit'] : self::DEFAULT_TITLE_LIMIT;
        $descriptionLimit = is_int($field->settings['descriptionLimit'] ?? null) ? $field->settings['descriptionLimit'] : self::DEFAULT_DESCRIPTION_LIMIT;
        $images = $source->assets($this->assetRules($field->settings), 1, self::SHARING_RATIO);

        return [
            'title' => rtrim(mb_substr(ucfirst($source->words(3, 6)), 0, $limit)),
            'description' => rtrim(mb_substr($source->sentence(), 0, $descriptionLimit)),
            ...($images === [] ? [] : ['image' => $images[0]]),
        ];
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $limits = [];

        foreach ([
            'titleLimit' => [self::DEFAULT_TITLE_LIMIT, SeoValue::TITLE_MAX_LENGTH],
            'descriptionLimit' => [self::DEFAULT_DESCRIPTION_LIMIT, SeoValue::DESCRIPTION_MAX_LENGTH],
        ] as $key => [$default, $max]) {
            $limit = $settings[$key] ?? $default;

            if (! is_int($limit) || $limit < 1 || $limit > $max) {
                $reader->fail($key, 'invalid');
            }

            $limits[$key] = is_int($limit) ? $limit : $default;
        }

        $reader->validate(['titleLimit', 'descriptionLimit']);

        return $limits;
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return SeoValue::check($value);
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return SeoValue::from($value)->toStored();
    }

    public function page(mixed $value): SeoValue
    {
        return SeoValue::from($value);
    }

    public function assetRules(array $settings): AssetRules
    {
        return new AssetRules([AssetKind::Image], refusedTypes: self::REFUSED_IMAGE_TYPES);
    }

    public function assetIds(mixed $value, array $settings): array
    {
        $image = SeoValue::from($value)->image;

        return $image === null ? [] : [$image];
    }

    public function withAssets(mixed $value, callable $asset, array $settings): mixed
    {
        if (! is_array($value) || ! is_string($value['image'] ?? null)) {
            return $value;
        }

        return ['image' => $asset($value['image'])] + $value;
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
        return ['seo'];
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

    /**
     * Not filterable; the image's ID is indexed so the library finds
     * where the asset is used.
     */
    public function indexKind(): IndexKind
    {
        return IndexKind::None;
    }

    public function index(mixed $value, array $settings): array
    {
        return array_map(IndexValue::text(...), $this->assetIds($value, $settings));
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return null;
    }
}
