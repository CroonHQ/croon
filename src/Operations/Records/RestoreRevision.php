<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\ChangeOrigin;
use Croon\Content\FieldValues;
use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Brings back a revision (`id`) as the record's draft: its values and
 * languages are saved as a new draft, checked as an editor's save of every
 * field would be (types, validations, links, unique values, and the
 * languages the actor may edit, also those it adds or removes), so values
 * kept from before a field changed type are refused rather than stored
 * malformed. It never publishes: the site keeps its version until someone
 * publishes. Needs the edit action on the model; the answer is that of
 * `records.update`, and the history gains a revision for the save.
 * `version` is the record's draft as the person saw it when restoring
 * (see `RecordOperation::assertCurrent()`).
 */
final readonly class RestoreRevision extends RevisionOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function name(): string
    {
        return 'records.restoreRevision';
    }

    public function describe(): Description
    {
        return new Description(
            "Brings back a revision as the record's draft, checked as an editor's save would be; it never publishes. Takes the ID of a revision, not of the record, and answers as `records.update` does.",
            Shape::object([
                'id' => Shape::uuid('ID of the revision.'),
                'version' => self::versionShape(true),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input, response: true, version: true);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$revision, $record, $model, $schema] = $this->loadRevision($input->id, $context, ContentAction::Edit);
        $this->assertCurrent($record, $input->version, $context);
        $codes = RecordLocales::codes($revision->draftLocales, $schema);
        $current = RecordLocales::codes($record->draftLocales, $schema);

        foreach (array_merge(array_diff($codes, $current), array_diff($current, $codes)) as $locale) {
            $this->assertEditsLocale($context, $model, $locale, 'locales');
        }

        // A field whose type is missing is not presented, so it keeps the draft's value.
        $locked = array_filter($model->fields, fn(Field $field): bool => ! $this->types->provides($field));
        $kept = array_intersect_key($record->draft, array_flip(array_map(static fn(Field $field): string => $field->id, $locked)));
        $values = $this->values->apply($model, $schema, $codes, $this->editorValues($revision->asDraftOf($record), $model, $schema, $codes), $kept, self::complete($model, false));
        $this->checkWriteRules($context, $model, $schema, $record->draft, $values, array_values(array_unique([...$current, ...$codes])));
        $this->checkReferences($model, $schema, $values, array_map(static fn(Field $field): string => $field->apiKey, $model->fields), $context, $record->draft);
        $this->checkUnique($model, $values, $record->id);
        $saved = $this->records->withOrigin(ChangeOrigin::Restore)
            ->saveDraft($record, $model, $schema, $values, RecordLocales::resolve($revision->draftLocales, $schema), $context->actor->id);

        $changed = $input->response === RecordResponse::Summary ? $this->changedKeys($model, $schema, $record->draft, $saved->draft) : null;

        return $this->respondSaved($saved, $model, $schema, $context, $input->response, $changed);
    }

    /**
     * The revision's values as an editor sends them, by API name, with
     * translated values only in the languages it keeps.
     *
     * @param  list<string>  $codes
     * @return array<string, mixed>
     */
    private function editorValues(Record $draft, Model $model, Schema $schema, array $codes): array
    {
        $fields = new FieldValues($this->types);
        $values = [];

        foreach ($model->fields as $field) {
            if (! array_key_exists($field->id, $draft->draft) || ! $this->types->provides($field)) {
                continue;
            }

            $value = $draft->draft[$field->id];
            $values[$field->apiKey] = $field->localized && is_array($value)
                ? array_map(static fn(mixed $single): mixed => $fields->asInput($field, $single, $schema), array_intersect_key($value, array_flip($codes)))
                : $fields->asInput($field, $value, $schema);
        }

        return $values;
    }
}
