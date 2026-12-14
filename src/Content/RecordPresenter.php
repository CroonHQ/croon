<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\JsonType;
use Croon\Schema\FieldTypes\ServesList;
use Croon\Schema\FieldTypes\SlugType;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Turns stored records into API responses: values keyed by API name instead
 * of field ID (inside blocks too), and dates in ISO 8601. Sites read an
 * empty list field as an empty list, a field the values hide (see
 * `HiddenFields`) as an empty one, and the place of a record of a model
 * with a manual order as `meta.position`.
 */
final readonly class RecordPresenter
{
    private FieldTypes $types;

    private FieldValues $values;

    private HiddenFields $hidden;

    /**
     * @param  FieldTypes  $types  the installation's field types
     */
    public function __construct(FieldTypes $types)
    {
        $this->types = $types;
        $this->values = new FieldValues($this->types);
        $this->hidden = new HiddenFields($types->conditions(), $types);
    }

    /**
     * What sites read for a field without a value: an empty list for one
     * that holds lists, so they can always loop over it, and null otherwise.
     *
     * @return list<never>|null
     */
    public function emptyForSite(Field $field): ?array
    {
        $type = $this->types->find($field->type);

        return $type instanceof ServesList && $type->servesList($field->settings) ? [] : null;
    }

    /**
     * For editors: both versions, every language, and the languages of each
     * version (`locales` for the draft, `publishedLocales`): null when the
     * record follows every language of the project, otherwise its codes in
     * project order, without languages the project no longer has.
     * `meta.version` is the draft's version, which saves send back (see
     * `RecordOperation::assertCurrent()`). `sample` tells content made to
     * try a site with from the rest. A
     * `$view` keeps only part of the values (see `RecordView`): a version
     * left out, or both when no field is asked for, is not a member at all.
     *
     * @return array<string, mixed>
     */
    public function forEditor(Record $record, Model $model, Schema $schema, RecordView $view = new RecordView()): array
    {
        return [
            'id' => $record->id,
            'model' => $model->apiKey,
            'status' => $record->status($schema)->value,
            'locales' => RecordLocales::resolve($record->draftLocales, $schema),
            ...($view->fields === null ? [] : ['title' => RecordTitle::of($record, $model, $schema)]),
            ...($view->versions === RecordView::PUBLISHED || $view->fields === [] ? [] : ['draft' => (object) $this->byApiKey($model, $schema, $record->draft, $view)]),
            ...($view->versions === RecordView::DRAFT || $view->fields === [] ? [] : ['published' => $record->published === null ? null : (object) $this->byApiKey($model, $schema, $record->published, $view)]),
            'publishedLocales' => $record->published === null ? null : RecordLocales::resolve($record->publishedLocales, $schema),
            'meta' => [...$record->dates(Version::Draft), 'version' => $record->version],
            'sample' => $record->sample,
        ];
    }

    /**
     * A record as another answer lists it (the dashboard's recent edits,
     * the records that link to a record or use an asset): no values, which
     * can be long in every language, but its title, and its model's ID.
     *
     * @return array{record: array<string, mixed>, title: string, modelId: string}
     */
    public function listed(Record $record, Model $model, Schema $schema): array
    {
        $summary = $this->forEditor($record, $model, $schema);
        unset($summary['draft'], $summary['published']);

        return ['record' => $summary, 'title' => RecordTitle::of($record, $model, $schema), 'modelId' => $model->id];
    }

    /**
     * For sites: one version and one language. A translated value missing in
     * `$locale` falls back to `$fallbackLocale` (the primary language while
     * the record is written in it), or stays empty without one; a slug never
     * falls back. `$fields`
     * limits the values returned; `$expand` turns the values of some fields
     * into what sites read instead, such as relation IDs into records. A
     * record of a model with a manual order has its `meta.position`, so a
     * site that keeps its own copy (the sync API) can put it in order. A
     * field the values hide in `$locale`, as they are served (fallbacks
     * included), is served empty.
     *
     * @param  list<string>|null  $fields  API names to return, or null for all
     * @param  array<string, callable(mixed): mixed>  $expand  by field ID
     * @return array<string, mixed>
     */
    public function forSite(
        Record $record,
        Version $version,
        Model $model,
        string $locale,
        ?string $fallbackLocale,
        ?array $fields = null,
        array $expand = [],
    ): array {
        $values = $record->values($version) ?? [];
        $output = ['id' => $record->id, 'model' => $model->apiKey];
        $hidden = $this->hiddenForSite($model, $values, $locale, $fallbackLocale);

        foreach ($model->fields as $field) {
            if (($fields !== null && ! in_array($field->apiKey, $fields, true)) || ! $this->types->provides($field)) {
                continue;
            }

            $value = in_array($field->id, $hidden, true) ? null : $this->servedValue($field, $values, $locale, $fallbackLocale);

            if ($value !== null && isset($expand[$field->id])) {
                $value = $expand[$field->id]($value);
            }

            $type = $this->types->find($field->type);

            if ($type instanceof JsonType) {
                $value = $type->open($value);
            }

            $output[$field->apiKey] = $value ?? $this->emptyForSite($field);
        }

        $meta = $record->dates($version);

        return $output + ['meta' => $model->defaultOrder?->isManual() === true ? $meta + ['position' => $record->position] : $meta];
    }

    /**
     * The IDs of the fields that stored `$values` hide for sites reading
     * `$locale`: worked out on the values as they are served, a translated
     * one falling back to `$fallbackLocale` where it has none.
     *
     * @param  array<string, mixed>  $values  stored values of the version shown
     * @return list<string>
     */
    public function hiddenForSite(Model $model, array $values, string $locale, ?string $fallbackLocale): array
    {
        if (! $this->hidden->canHide($model)) {
            return [];
        }

        $served = [];

        foreach ($model->fields as $field) {
            $value = $this->servedValue($field, $values, $locale, $fallbackLocale);

            if ($value !== null) {
                $served[$field->id] = $field->localized ? [$locale => $value] : $value;
            }
        }

        return $this->hidden->of($model, $served, $locale);
    }

    /**
     * The stored value of `$field` sites read in `$locale`, falling back to
     * `$fallbackLocale` where it has none, except a slug.
     *
     * @param  array<string, mixed>  $values
     */
    private function servedValue(Field $field, array $values, string $locale, ?string $fallbackLocale): mixed
    {
        $value = $values[$field->id] ?? null;

        if (! $field->localized) {
            return $value;
        }

        if (! is_array($value)) {
            return null;
        }

        // A site finds a record by its slug in the language it reads, so
        // another language's slug would lead it to an address with nothing.
        if ($fallbackLocale === null || $this->types->find($field->type) instanceof SlugType) {
            return $value[$locale] ?? null;
        }

        return $value[$locale] ?? $value[$fallbackLocale] ?? null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function byApiKey(Model $model, Schema $schema, array $values, RecordView $view): array
    {
        $output = [];

        foreach ($model->fields as $field) {
            // A field whose type is missing is locked: it is not served.
            if (! array_key_exists($field->id, $values) || ! $this->types->provides($field)) {
                continue;
            }

            if ($view->fields !== null && ! in_array($field->apiKey, $view->fields, true)) {
                continue;
            }

            $value = $values[$field->id];

            if ($field->localized && is_array($value) && $view->locales !== null) {
                $value = array_intersect_key($value, array_flip($view->locales));
            }

            $output[$field->apiKey] = $field->localized && is_array($value)
                ? array_map(fn(mixed $single): mixed => $this->values->forEditor($field, $single, $schema), $value)
                : $this->values->forEditor($field, $value, $schema);
        }

        return $output;
    }
}
