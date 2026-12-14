<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\ActorNames;
use Croon\Content\RecordCopy;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\ModelKind;

/**
 * Creates a draft record that copies another (`id`): the values of its
 * draft, in the languages it is written in, whether or not the original
 * is published. The copy is a record of its own (see `RecordCopy`): its
 * blocks get new IDs, and values of `unique` fields are named as copies
 * (`about-copy`, `About (copy)`) or left empty when their type cannot.
 * It is never published, scheduled, or a sample.
 * In a model ordered by hand it goes right after the original; elsewhere
 * the model's order places it.
 * The actor creates the copy, so the record write rules decide its
 * values and languages as if they had sent them to `records.create`
 * (`apiName.locale: forbidden`, `locales.N: forbidden`); values equal to
 * the model's defaults are not theirs, as there. A singleton has
 * one record (`singleton_exists`).
 */
final readonly class DuplicateRecord extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function __construct(
        LiveSchema $schema,
        RecordRepository $records,
        RecordValues $values,
        FieldTypes $types,
        UniqueValues $unique,
        ConvertingModels $converting,
        ActorNames $actors,
        AssetRepository $assets,
        RecordWriteRules $rules,
        private RecordCopy $copy,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'records.duplicate';
    }

    public function describe(): Description
    {
        return new Description(
            "Creates a draft record that copies another record's draft in every language it is written in, and returns the copy. Values of unique fields are renamed as copies (`about-copy`) or left empty, blocks get new IDs, and the copy is never published.",
            Shape::object([
                'id' => Shape::uuid('ID of the record to copy.'),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input, response: true);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Create);

        if ($model->kind === ModelKind::Singleton) {
            throw new OperationDenied('singleton_exists');
        }

        // Languages the project no longer has are not the copy's.
        $locales = RecordLocales::resolve($record->draftLocales, $schema);
        $codes = RecordLocales::codes($locales, $schema);
        $values = $this->copy->values($record, $model, $schema);
        $this->assertEditsLocales($context, $model, $locales);
        $this->checkWriteRules($context, $model, $schema, $this->values->defaults($model, $codes[0]), $values, $codes);
        $this->checkUnique($model, $values, null);

        $copy = $this->records->create($model, $schema, $values, $locales, $context->actor->id);

        if ($model->defaultOrder?->isManual() === true) {
            $copy = $this->records->move($copy, $model, $record);
        }

        return $this->respondSaved($copy, $model, $schema, $context, $input->response);
    }
}
