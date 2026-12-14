<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use Croon\Support\JsonObjects;
use JsonException;

/**
 * Any JSON value but `null` (an object, a list, a text, a number, or a
 * boolean) of at most 100,000 bytes once encoded, for data no other type
 * describes. It is returned as it was sent, every object included, and
 * never indexed. Values are held as `JsonObjects` holds them, so `{}` is
 * never taken for `[]`; `open()` gives them back to encode.
 */
final readonly class JsonType implements FieldType, TypedForSites, MakesSamples
{
    public const int MAXIMUM_BYTES = 100_000;

    /** Nesting a JSON value may reach, well below what stored records can be read back with. */
    public const int MAXIMUM_DEPTH = 32;

    public function name(): string
    {
        return 'json';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'JsonValue';
    }

    public function sample(Field $field, SampleSource $source): mixed
    {
        return ['label' => $source->words(1, 3), 'value' => $source->integer(1, 100)];
    }

    public function normalizeSettings(array $settings): array
    {
        (new Settings($settings))->validate([]);

        return [];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if ($value === null) {
            return 'invalid';
        }

        try {
            $encoded = json_encode(JsonObjects::open($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION, self::MAXIMUM_DEPTH);
        } catch (JsonException $exception) {
            return $exception->getCode() === JSON_ERROR_DEPTH ? 'too_deep' : 'invalid';
        }

        return strlen($encoded) > self::MAXIMUM_BYTES ? 'too_long' : null;
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return JsonObjects::hold($value);
    }

    /**
     * A stored value as clients read it, ready to encode.
     */
    public function open(mixed $value): mixed
    {
        return JsonObjects::open($value);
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
        return ['code'];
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
}
