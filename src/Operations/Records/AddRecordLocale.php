<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\RecordLocales;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;

/**
 * Adds a language of the project (`locale`) to a record (`id`): its draft
 * is then written in it too. With `copyFrom`, a language of the record,
 * every translated value in it is copied into the new language, and the
 * copied values of unique fields are checked against other records in the
 * new language only (`apiName.locale: not_unique`); without it,
 * the new language starts empty. A record that follows every language
 * already has them all (`locale: duplicate`). The list stays explicit even
 * when it then holds every language, so languages added to the project
 * later are not added to the record. The actor must be able to edit the
 * new language (`locale: forbidden`). It is made from the draft at
 * `version` (see `RecordOperation::assertCurrent()`).
 */
final readonly class AddRecordLocale extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function name(): string
    {
        return 'records.addLocale';
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a project language to a record, optionally copying every translated value from another language of the record. Refuses a language the record already has or the actor may not edit.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'version' => self::versionShape(true),
                'locale' => Shape::string('Language code of the project to add, such as `en` or `pt-BR`.'),
                'copyFrom' => Shape::string('Language code of the record to copy translated values from; without it the new language starts empty.')->nullable()->optional(),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordLocaleInput
    {
        return self::recordLocale($input, copyFrom: true);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordLocaleInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Edit);
        $this->assertCurrent($record, $input->version, $context);
        $this->assertEditsLocale($context, $model, $input->locale);
        $current = RecordLocales::codes($record->draftLocales, $schema);
        $errors = [];

        if ($schema->locale($input->locale) === null) {
            $errors['locale'] = 'unknown_locale';
        } elseif (in_array($input->locale, $current, true)) {
            $errors['locale'] = 'duplicate';
        }

        if ($input->copyFrom !== null && ! in_array($input->copyFrom, $current, true)) {
            $errors['copyFrom'] = 'unknown_locale';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $locales = RecordLocales::codes([...$current, $input->locale], $schema);
        $values = $input->copyFrom === null
            ? $this->values->withoutLocale($model, $record->draft, $input->locale)
            : $this->values->copyLocale($model, $record->draft, $input->copyFrom, $input->locale, $locales);

        // Copied values are written by the actor, so the record write rules decide them as any change.
        if ($input->copyFrom !== null) {
            $this->checkWriteRules($context, $model, $schema, $record->draft, $values, $locales);
            $this->checkUnique($model, $this->values->inLocale($model, $values, $input->locale), $record->id);
        }

        $saved = $this->records->saveDraft($record, $model, $schema, $values, $locales, $context->actor->id);

        return $this->respond($saved, $model, $schema, $context, $input->response);
    }
}
