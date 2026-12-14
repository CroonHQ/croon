<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A calendar date (`2026-11-14`) or, with `includeTime`, a moment in UTC
 * (`2026-11-14T09:30:00Z`). Filters compare them as text, so what a
 * filter sends is first written as the field stores it.
 */
final readonly class DateTimeType implements FieldType, TypedForSites, MakesSamples, FitsForms
{
    use IndexesAsText;

    public function name(): string
    {
        return 'dateTime';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    /**
     * A moment of the last year.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $moment = $source->now()->setTimezone(new DateTimeZone('UTC'))->modify(sprintf('-%d minutes', $source->integer(0, 525_600)));

        return $moment->format($field->settings['includeTime'] === true ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d');
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $includeTime = $reader->bool('includeTime', true);
        $reader->validate(['includeTime']);

        return ['includeTime' => $includeTime];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        $format = $settings['includeTime'] === true ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d';
        $parsed = is_string($value) ? DateTimeImmutable::createFromFormat('!' . $format, $value) : false;

        return $parsed !== false && $parsed->format($format) === $value ? null : 'invalid';
    }

    /**
     * A calendar date or a moment, also one with its offset or milliseconds
     * (`2026-11-14T10:30:00.000+01:00`, as `toISOString()` writes them), in
     * UTC and whole seconds. A date is its first moment, whichever of the
     * two the field holds. Null for anything else.
     */
    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        $withTime = $settings['includeTime'] === true;

        if ($this->validate($value, ['includeTime' => false]) === null) {
            return IndexValue::text($withTime ? "{$value}T00:00:00Z" : $value);
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value, $match) !== 1) {
            return null;
        }

        $moment = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $match[1] . $match[2]);

        // A date that does not exist (30 February) is read as another one.
        if ($moment === false || $moment->format('Y-m-d\TH:i:s') !== $match[1]) {
            return null;
        }

        $utc = $moment->setTimezone(new DateTimeZone('UTC'));

        return IndexValue::text($utc->format(! $withTime && $utc->format('His') === '000000' ? 'Y-m-d' : 'Y-m-d\TH:i:s\Z'));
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
        return [];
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
