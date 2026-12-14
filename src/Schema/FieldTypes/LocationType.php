<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * A point on Earth, `{"latitude": 41.39, "longitude": 2.17}`, in decimal
 * degrees (latitude from -90 to 90, longitude from -180 to 180). Whole
 * numbers are kept as given. It is not indexed.
 */
final readonly class LocationType implements FieldType, TypedForSites, MakesSamples
{
    public function name(): string
    {
        return 'location';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'Coordinates';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return ['latitude' => $source->integer(-6000, 7000) / 100, 'longitude' => $source->integer(-18_000, 18_000) / 100];
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_array($value) || count($value) !== 2) {
            return 'invalid';
        }

        $latitude = $value['latitude'] ?? null;
        $longitude = $value['longitude'] ?? null;

        return self::within($latitude, 90) && self::within($longitude, 180) ? null : 'invalid';
    }

    /**
     * Latitude first, whatever order the value came in.
     */
    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return is_array($value) ? ['latitude' => $value['latitude'] ?? null, 'longitude' => $value['longitude'] ?? null] : $value;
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
        return ['coordinates'];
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
        return IndexKind::None;
    }

    public function index(mixed $value, array $settings): array
    {
        return [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return null;
    }

    private static function within(mixed $degrees, int $limit): bool
    {
        return (is_int($degrees) || is_float($degrees)) && $degrees >= -$limit && $degrees <= $limit;
    }
}
