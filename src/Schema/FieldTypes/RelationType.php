<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\Ids;
use Croon\Schema\ModelKind;
use Croon\Support\Lists;
use Croon\Support\Uuid;

/**
 * A link to one record (`relation`) or an ordered list of records
 * (`relations`) of the models named in `models`, by model ID, so renaming a
 * model never breaks the link. The schema validator checks those models exist.
 */
final readonly class RelationType implements FieldType, ReferencesRecords, ServesList, TypedForSites, MakesSamples
{
    use IndexesAsText;

    private const string RECORD_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    public function __construct(private bool $multiple = false) {}

    public function name(): string
    {
        return $this->multiple ? 'relations' : 'relation';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    /**
     * A record of the field's models, or up to three for a list; none
     * while those models have no records.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $ids = $source->records($this->recordModels($field->settings), $this->multiple ? $source->integer(1, 3) : 1);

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
        $models = $reader->stringList('models', Ids::MODEL_PATTERN);
        $reader->validate(['models']);

        return ['models' => $models];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        if (! $this->multiple) {
            return is_string($value) && preg_match(self::RECORD_ID, $value) === 1 ? null : 'invalid';
        }

        $ids = Lists::uniqueStrings($value);

        return $ids !== null && array_filter($ids, static fn(string $id): bool => preg_match(self::RECORD_ID, $id) !== 1) === []
            ? null
            : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $value;
    }

    public function recordModels(array $settings): array
    {
        return $this->referencedModels($settings);
    }

    public function recordIds(mixed $value, array $settings): array
    {
        $ids = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter($ids, is_string(...))));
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
        return true;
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
     * Only a record ID: nothing else is stored.
     */
    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return preg_match(Uuid::PATTERN, $value) === 1 ? IndexValue::text($value) : null;
    }
}
