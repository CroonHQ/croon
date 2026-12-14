<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Config\Environment;
use Croon\Content\ActorNames;
use Croon\Content\FieldValues;
use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\Samples\SampleValues;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Media\SampleImages;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Records\RecordOperation;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\ReferencesRecords;
use Croon\Schema\Ids;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Support\Clock;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use Random\Randomizer;
use Throwable;

/**
 * Makes sample records of a model (`modelId`, `count` of them, 10 unless
 * told): content made up from each field's type, in every language of the
 * project, with blocks, and with relations to records that exist, so a
 * site can be built and tried before there is real content. A model the
 * new records would link to and that has no records yet gets a few
 * samples first. Each record is created as `records.create` creates it,
 * marked as a sample so `samples.delete` removes it later, and published
 * (`publish`, true unless told) when nothing it needs is missing: a
 * field nothing could be made for stays empty and is listed in
 * `unfilled`. Fields that take images get sample images, a few of each
 * shape, drawn when the library has too few (`SampleImages`) and the
 * actor manages media. A structural tool for building a site, so it
 * needs `schema.manage` besides `content.manage` and the content scope (see
 * `RecordOperation::assertManagesContent()`), and it runs in development
 * only (`development_only` elsewhere): made-up content has no place where
 * the client writes.
 */
final readonly class GenerateSamples extends RecordOperation
{
    /** The most records one call makes of the model asked for. */
    public const int MAXIMUM = 50;

    /** How many when the call does not say. */
    public const int DEFAULT = 10;

    /** Samples made of a model without records that the new ones link to. */
    private const int RELATED = 3;

    /** Tries at one record whose values clash with a unique field's. */
    private const int ATTEMPTS = 3;

    private FieldValues $fields;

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
        private Environment $environment,
        private Clock $clock,
        private Randomizer $random,
        private SampleImages $images,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
        $this->fields = new FieldValues($types);
    }

    public function name(): string
    {
        return 'samples.generate';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function describe(): Description
    {
        return new Description(
            'Makes sample records of a model, with made-up values in every language, blocks, relations to existing records, and placeholder images, all marked as samples so `samples.delete` removes them later. Development only. Text is placeholder Latin unless a field name says what it holds (email, city, price…): for realistic content, write records with `records.create` and `sample: true` instead.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits. A singleton gets its one record; block models have no records.'),
                'count' => Shape::integer('How many records to make. 10 by default.', 1, self::MAXIMUM)->optional(),
                'publish' => Shape::boolean('False to leave the records as drafts. True by default: each is published when nothing it needs is missing.')->optional(),
            ]),
        );
    }

    public function parse(array $input): GenerateSamplesInput
    {
        $reader = new Input($input);
        $modelId = $reader->matching('modelId', Ids::MODEL_PATTERN);
        $count = $reader->int('count', self::DEFAULT, 1, self::MAXIMUM);
        $publish = $reader->bool('publish', true);
        $reader->validate();

        return new GenerateSamplesInput($modelId, $count, $publish);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof GenerateSamplesInput);

        if ($this->environment !== Environment::Development) {
            throw new OperationDenied('development_only');
        }

        self::assertManagesContent($context);
        $schema = $this->schema->load();
        $model = $schema->model($input->modelId)
            ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->modelId));

        self::authorize($context, $model->id, ContentAction::Create);

        if ($input->publish) {
            self::authorize($context, $model->id, ContentAction::Publish);
        }

        if ($model->kind === ModelKind::Block) {
            throw new OperationDenied('block_model');
        }

        // Samples stand in for content; a form's records are what visitors send.
        if ($model->kind->holdsSubmissions()) {
            throw new OperationDenied('form_records');
        }

        if ($model->kind === ModelKind::Singleton && $this->records->countForModel($model->id) > 0) {
            throw new OperationDenied('singleton_exists');
        }

        $samples = new SampleValues($this->types, $this->records, $this->assets, $this->clock, $this->random, $schema, $context->actor->access->scope, $context->actor->can(Permission::ManageMedia) ? $this->images : null, $context->actor->id);
        $created = [];

        try {
            $this->make($model, $input->count, $input->publish, $schema, $samples, $context, [], $created);
        } catch (Throwable $exception) {
            // The images' rows go back with the rest of the call; their files would stay.
            array_map($this->images->discard(...), $samples->madeImages());

            throw $exception;
        }

        return ['created' => $created, 'unfilled' => $samples->unfilled()];
    }

    /**
     * Makes `$count` samples of a model (one of a singleton), after a few
     * of each model they would link to that has no records yet. `$making`
     * holds the models being made further up, which are not made again:
     * two models that link to each other get their records all the same,
     * the first ones without that link.
     *
     * @param  list<string>  $making
     * @param  list<array{id: string, modelId: string, published: bool}>  $created
     */
    private function make(Model $model, int $count, bool $publish, Schema $schema, SampleValues $samples, OperationContext $context, array $making, array &$created): void
    {
        $this->assertWritable($model->id);
        $making[] = $model->id;

        foreach ($this->emptyTargets($model, $schema, $context, $making) as $target) {
            $this->make($target, self::RELATED, $publish, $schema, $samples, $context, $making, $created);
        }

        $publishes = $publish && $context->actor->access->scope->allows($model->id, ContentAction::Publish);

        for ($left = $model->kind === ModelKind::Singleton ? 1 : $count; $left > 0; $left--) {
            $record = $this->create($model, $schema, $samples, $context);

            if ($publishes && $this->missingToPublish($record, $model, $schema) === []) {
                $record = $this->records->publish($record, $model, $schema, $context->actor->id);
            }

            $samples->remember($record);
            $created[] = ['id' => $record->id, 'modelId' => $model->id, 'published' => $record->published !== null];
        }
    }

    /**
     * One sample record, written in every language. Made-up values may
     * repeat one a unique field already holds: the record is made again,
     * a few times, before the clash is answered as any other.
     *
     * @throws ValidationFailed
     */
    private function create(Model $model, Schema $schema, SampleValues $samples, OperationContext $context): Record
    {
        $locales = RecordLocales::codes(null, $schema);

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->createDraft($model, $schema, $samples->forRecord($model, $locales), null, true, $context, sample: true);
            } catch (ValidationFailed $exception) {
                if ($attempt === self::ATTEMPTS || array_diff($exception->errors, ['not_unique']) !== []) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * The models to fill before `$model`: for each of its fields that
     * points at records, its own or inside its blocks, and whose models
     * have none, the first of them the actor may create records in.
     *
     * @param  list<string>  $making
     * @return list<Model>
     */
    private function emptyTargets(Model $model, Schema $schema, OperationContext $context, array $making): array
    {
        $scope = $context->actor->access->scope;
        $targets = [];

        foreach ($model->fields as $field) {
            foreach ($this->fields->nestedFields($field, $schema) as $nested) {
                $type = $this->types->find($nested->type);
                $candidates = array_values(array_filter(array_map(
                    $schema->model(...),
                    $type instanceof ReferencesRecords ? $type->recordModels($nested->settings) : [],
                )));

                foreach ($candidates as $candidate) {
                    if (in_array($candidate->id, $making, true) || isset($targets[$candidate->id]) || $this->records->countForModel($candidate->id) > 0) {
                        continue 2;
                    }
                }

                foreach ($candidates as $candidate) {
                    if ($scope->reads($candidate->id) && $scope->allows($candidate->id, ContentAction::Create)) {
                        $targets[$candidate->id] = $candidate;

                        break;
                    }
                }
            }
        }

        return array_values($targets);
    }
}
