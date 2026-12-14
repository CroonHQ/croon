<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\Ids;
use Croon\Schema\ModelKind;
use Croon\Support\Slugifier;

/**
 * The part of a record's address that names it, such as `hello-world`:
 * lowercase ASCII letters and digits in words joined by single hyphens, up
 * to 255 characters. `source` (optional) names a text field of the same
 * model the panel fills the slug from while the editor has not changed it
 * by hand; the server never makes slugs itself. Indexed as text, so sites
 * find records with `filter[slug]=…`.
 */
final readonly class SlugType implements FieldType, TypedForSites, MakesSamples, NamesCopies
{
    use IndexesAsText;

    public const int MAXIMUM_LENGTH = 255;

    public const string PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    public function name(): string
    {
        return 'slug';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    /**
     * The slug of the sample of its `source` field, as the panel fills
     * it, or of a few words without one, as long as `length` asks.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $from = is_string($field->settings['source'] ?? null) ? $source->sibling($field->settings['source']) : null;
        $slugifier = new Slugifier();
        $slug = $slugifier->slug(is_string($from) ? $from : $source->words(2, 4));
        [$min, $max] = SampleLength::bounds($field);

        while ($slug !== '' && strlen($slug) < $min) {
            $slug .= '-' . $slugifier->slug($source->words(1, 2));
        }

        $slug = rtrim(substr($slug, 0, min($max ?? self::MAXIMUM_LENGTH, self::MAXIMUM_LENGTH)), '-');

        return $slug === '' ? null : $slug;
    }

    /**
     * `about-copy`, then `about-copy-2`.
     */
    public function copyOf(mixed $value, int $number): mixed
    {
        return (is_string($value) ? $value : '') . ($number === 1 ? '-copy' : "-copy-{$number}");
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $source = $reader->optionalString('source', Ids::FIELD_PATTERN);
        $reader->validate(['source']);

        return $source === null ? [] : ['source' => $source];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            return 'invalid';
        }

        return strlen($value) > self::MAXIMUM_LENGTH ? 'too_long' : null;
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
        return ['unique', 'length'];
    }

    public function editors(array $settings): array
    {
        return ['input'];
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
        return is_string($settings['source'] ?? null) ? ['source' => $settings['source']] : [];
    }

    /**
     * A slug is made from a single line of text.
     */
    public function canReferenceField(string $type): bool
    {
        return $type === 'text';
    }
}
