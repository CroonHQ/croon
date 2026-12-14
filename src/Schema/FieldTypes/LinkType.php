<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\Ids;
use Croon\Schema\ModelKind;
use Croon\Seo\WebAddress;
use Croon\Support\Lists;

/**
 * Where a link goes: a path of the site (`{"type": "path", "value":
 * "/contact"}`), an absolute address (`"url"`), or a record (`"record"`, by
 * ID) of the models named in `models`. Without models it links to paths and
 * addresses only.
 */
final readonly class LinkType implements FieldType, ServesRecordLink, TypedForSites, MakesSamples
{
    use IndexesAsText;

    private const string RECORD_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    public function name(): string
    {
        return 'link';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        $models = $this->recordModels($settings);

        return $models === [] ? 'PathLink | UrlLink' : sprintf('PathLink | UrlLink | RecordLink<%s>', $names->apiNames($models));
    }

    /**
     * A record of the field's models when they have one, else a path.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $models = $this->recordModels($field->settings);
        $ids = $models === [] ? [] : $source->records($models, 1);

        return $ids === []
            ? ['type' => 'path', 'value' => '/' . str_replace(' ', '-', $source->words(1, 2))]
            : ['type' => 'record', 'value' => $ids[0]];
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $models = ($settings['models'] ?? []) === [] ? [] : $reader->stringList('models', Ids::MODEL_PATTERN);
        $reader->validate(['models']);

        return ['models' => $models];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! is_array($value) || count($value) !== 2 || ! is_string($value['type'] ?? null) || ! is_string($value['value'] ?? null)) {
            return 'invalid';
        }

        $valid = match ($value['type']) {
            'path' => self::isPath($value['value']),
            'url' => WebAddress::isValid($value['value']),
            'record' => preg_match(self::RECORD_ID, $value['value']) === 1 && $this->recordModels($settings) !== [],
            default => false,
        };

        return $valid ? null : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return is_array($value) ? ['type' => $value['type'] ?? null, 'value' => $value['value'] ?? null] : null;
    }

    public function recordModels(array $settings): array
    {
        return $this->referencedModels($settings);
    }

    public function recordIds(mixed $value, array $settings): array
    {
        return is_array($value) && ($value['type'] ?? null) === 'record' && is_string($value['value'] ?? null) ? [$value['value']] : [];
    }

    public function linkForSite(mixed $value, callable $target, array $settings): ?array
    {
        $type = is_array($value) ? $value['type'] ?? null : null;
        $to = is_array($value) ? $value['value'] ?? null : null;

        if (! is_string($type) || ! is_string($to)) {
            return null;
        }

        if ($type !== 'record') {
            return ['type' => $type, 'url' => $to];
        }

        $record = $target($to);

        return $record === null ? null : ['type' => $type, 'record' => $to, ...$record];
    }

    public function index(mixed $value, array $settings): array
    {
        return is_array($value) && is_string($value['value'] ?? null) ? [IndexValue::text($value['value'])] : [];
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
        return Lists::uniqueStrings($settings['models'] ?? null) ?? [];
    }

    public function canReference(ModelKind $kind): bool
    {
        return $kind->holdsContent();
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
     * A path from the site's root, with an optional query and fragment.
     * Two slashes would name another host, so they are refused.
     */
    private static function isPath(string $value): bool
    {
        return strlen($value) <= WebAddress::MAX_LENGTH
            && preg_match('/^\/(?!\/)[' . WebAddress::URI_CHARACTERS . ']*$/D', $value) === 1;
    }
}
