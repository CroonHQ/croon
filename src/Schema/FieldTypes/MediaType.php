<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Media\AssetKind;
use Croon\Media\FileTypes;
use Croon\Media\SvgSanitizer;
use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use Croon\Support\Lists;
use Croon\Support\Uuid;

/**
 * Assets of the media library: one (`media`) or an ordered list of
 * distinct ones (`gallery`), by asset ID. Settings: `kinds`, the kinds of
 * asset it accepts (`image` by default); `svg`, false when its images may
 * not be SVGs (absent, as it is unless set, accepts them, so older schemas
 * read and hash as before); `extensions`, the only file extensions it
 * accepts within its kinds (`["vtt", "srt"]`; absent, any); `minSize` and `maxSize`, optional
 * file size limits in bytes; and `aspectRatio`, an optional hint such as
 * `16:9` that the panel shows editors (never enforced, since crops are
 * made from the focal point). Values are indexed by asset ID, so sites
 * filter by them (`filter[cover][exists]=true`). There are no conversions
 * to or from these types.
 */
final readonly class MediaType implements FieldType, ReferencesAssets, ServesList, TypedForSites, MakesSamples
{
    use IndexesAsText;

    private const string ASSET_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    private const string ASPECT_RATIO = '/^[1-9][0-9]{0,2}:[1-9][0-9]{0,2}$/';

    /** The largest size limit: 10 GB, in bytes. */
    private const int MAX_SIZE = 10_737_418_240;

    public function __construct(private bool $multiple = false) {}

    public function name(): string
    {
        return $this->multiple ? 'gallery' : 'media';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'Asset';
    }

    /**
     * An asset the field accepts, or two to four for a gallery: sample
     * images of its `aspectRatio` where it takes images; none while
     * nothing fits.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $ratio = $field->settings['aspectRatio'] ?? null;
        $ids = $source->assets($this->assetRules($field->settings), $this->multiple ? $source->integer(2, 4) : 1, is_string($ratio) ? $ratio : null);

        if ($ids === []) {
            return null;
        }

        return $this->multiple ? $ids : $ids[0];
    }

    public function servesList(array $settings): bool
    {
        return $this->multiple;
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $kinds = $reader->subset('kinds', AssetKind::names(), [AssetKind::Image->value]);
        // Stored only when it refuses them, and only for a field that takes images.
        $svg = $reader->bool('svg', true) || ! in_array(AssetKind::Image->value, $kinds, true) ? [] : ['svg' => false];
        $extensions = FileTypes::extensions($settings['extensions'] ?? []);

        if ($extensions === null || array_filter($extensions, FileTypes::refuses(...)) !== []) {
            $reader->fail('extensions', 'invalid');
        } elseif (array_filter($extensions, static fn(string $extension): bool => ! in_array((FileTypes::EXTENSIONS[$extension] ?? AssetKind::File)->value, $kinds, true)) !== []) {
            // An extension of a kind the field does not take would never be accepted.
            $reader->fail('extensions', 'outside_kinds');
        }

        $aspect = $reader->optionalString('aspectRatio', self::ASPECT_RATIO);
        $sizes = [];

        if ($kinds === []) {
            $reader->fail('kinds', 'required');
        }

        foreach (['minSize', 'maxSize'] as $key) {
            $size = $settings[$key] ?? null;

            if ($size !== null && (! is_int($size) || $size < 1 || $size > self::MAX_SIZE)) {
                $reader->fail($key, 'invalid');
            } elseif ($size !== null) {
                $sizes[$key] = $size;
            }
        }

        if (isset($sizes['minSize'], $sizes['maxSize']) && $sizes['minSize'] > $sizes['maxSize']) {
            $reader->fail('maxSize', 'invalid');
        }

        $reader->validate(['kinds', 'svg', 'extensions', 'minSize', 'maxSize', 'aspectRatio']);

        return ['kinds' => $kinds, ...$svg, ...($extensions === null || $extensions === [] ? [] : ['extensions' => $extensions]), ...$sizes, ...($aspect === null ? [] : ['aspectRatio' => $aspect])];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! $this->multiple) {
            return is_string($value) && preg_match(self::ASSET_ID, $value) === 1 ? null : 'invalid';
        }

        $ids = Lists::uniqueStrings($value);

        return $ids !== null && array_filter($ids, static fn(string $id): bool => preg_match(self::ASSET_ID, $id) !== 1) === []
            ? null
            : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $value;
    }

    public function assetRules(array $settings): AssetRules
    {
        $kinds = array_values(array_filter(array_map(
            static fn(mixed $kind): ?AssetKind => is_string($kind) ? AssetKind::tryFrom($kind) : null,
            is_array($settings['kinds'] ?? null) ? $settings['kinds'] : [],
        )));
        $min = $settings['minSize'] ?? null;
        $max = $settings['maxSize'] ?? null;
        // As a sharing image refuses them (`SeoType`): an SVG is `unsupported_type`.
        $refused = ($settings['svg'] ?? true) === false ? [SvgSanitizer::MIME] : [];

        $extensions = FileTypes::extensions($settings['extensions'] ?? []) ?? [];

        return new AssetRules($kinds, is_int($min) ? $min : null, is_int($max) ? $max : null, $refused, $extensions);
    }

    public function assetIds(mixed $value, array $settings): array
    {
        return array_values(array_unique(array_filter(is_array($value) ? $value : [$value], is_string(...))));
    }

    /**
     * One asset (or null) for `media`, and a list of them for `gallery`.
     */
    public function withAssets(mixed $value, callable $asset, array $settings): mixed
    {
        if (! $this->multiple) {
            return is_string($value) ? $asset($value) : null;
        }

        return array_values(array_filter(array_map($asset, $this->assetIds($value, $settings)), static fn(mixed $item): bool => $item !== null));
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
        return ['library'];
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
     * Only an asset ID: nothing else is stored.
     */
    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return preg_match(Uuid::PATTERN, $value) === 1 ? IndexValue::text($value) : null;
    }
}
