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
 * Removes a language (`locale`) from a record (`id`): its translated values
 * in that language are deleted from the draft, and the published version
 * keeps it until the record is published again. A record that followed
 * every language then lists the others. A record keeps at least one
 * language (`locale: last_locale`), and the actor must be able to edit the
 * language (`locale: forbidden`). It is made from the draft at `version`
 * (see `RecordOperation::assertCurrent()`).
 */
final readonly class RemoveRecordLocale extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function name(): string
    {
        return 'records.removeLocale';
    }

    public function describe(): Description
    {
        return new Description(
            'Removes a language from a record, deleting its translated values in that language from the draft. A record keeps at least one language.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'version' => self::versionShape(true),
                'locale' => Shape::string('Language code to remove, such as `en` or `pt-BR`.'),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordLocaleInput
    {
        return self::recordLocale($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordLocaleInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Edit);
        $this->assertCurrent($record, $input->version, $context);
        $this->assertEditsLocale($context, $model, $input->locale);
        $current = RecordLocales::codes($record->draftLocales, $schema);
        $locales = array_values(array_diff($current, [$input->locale]));

        if ($locales === $current) {
            throw new ValidationFailed(['locale' => 'unknown_locale']);
        }

        if ($locales === []) {
            throw new ValidationFailed(['locale' => 'last_locale']);
        }

        $values = $this->values->withoutLocale($model, $record->draft, $input->locale);
        $saved = $this->records->saveDraft($record, $model, $schema, $values, $locales, $context->actor->id);

        return $this->respond($saved, $model, $schema, $context, $input->response);
    }
}
