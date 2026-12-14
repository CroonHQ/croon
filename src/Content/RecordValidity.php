<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * What a stored record would be refused for under a schema it was not saved
 * with, before that schema is applied: each version's values sent again as
 * an editor would send them (checked by type and validations, inside
 * blocks too, as finished content unless the draft of a model that saves
 * incomplete drafts), and the required values publishing needs in the
 * record's public languages. References to other records and assets are
 * not looked up: applying a schema never removes what they point at.
 */
final readonly class RecordValidity
{
    private RecordValues $values;

    private FieldValues $fields;

    public function __construct(private FieldTypes $types)
    {
        $this->values = new RecordValues($types);
        $this->fields = new FieldValues($types);
    }

    /**
     * Error codes of both versions by API name (or `apiName.locale`, with
     * the place inside blocks after it); none for a valid record.
     *
     * @return array<string, string>
     */
    public function errors(Record $record, Model $model, Schema $schema): array
    {
        $errors = $this->versionErrors($model, $schema, $record->draft, $record->draftLocales, ! $model->incompleteDrafts);

        return $record->published === null
            ? $errors
            : $errors + $this->versionErrors($model, $schema, $record->published, $record->publishedLocales, true);
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  list<string>|null  $storedLocales
     * @return array<string, string>
     */
    private function versionErrors(Model $model, Schema $schema, array $stored, ?array $storedLocales, bool $complete): array
    {
        $locales = RecordLocales::codes($storedLocales, $schema);
        $input = [];

        foreach ($model->fields as $field) {
            $value = $stored[$field->id] ?? null;

            // A field whose type is missing is locked, its values unchecked.
            if ($value === null || ! $this->types->provides($field)) {
                continue;
            }

            if (! $field->localized) {
                $input[$field->apiKey] = $this->fields->asInput($field, $value, $schema);

                continue;
            }

            $byLocale = [];

            foreach ($locales as $locale) {
                if (is_array($value) && array_key_exists($locale, $value)) {
                    $byLocale[$locale] = $this->fields->asInput($field, $value[$locale], $schema);
                }
            }

            if ($byLocale !== []) {
                $input[$field->apiKey] = $byLocale;
            }
        }

        try {
            $this->values->apply($model, $schema, $locales, $input, [], $complete);
            $errors = [];
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $public = array_values(array_intersect($locales, $schema->publicLocaleCodes()));

        return $errors + $this->values->missingRequired($model, $schema, $public, $stored);
    }
}
