<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Config\Environment;
use Croon\Content\ActorNames;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Content\UploadedValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\KeepsJsonObjects;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\PreparesAhead;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Ids;
use Croon\Schema\LiveSchema;
use Croon\Schema\Locales;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\NewRecordLocales;
use Croon\Schema\Schema;
use Croon\Support\JsonObjects;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Creates a draft record of a model (`modelId`) with `values` by API name.
 * Fields not sent get their default value. Required fields are checked when
 * publishing, so drafts can be incomplete; a model that saves incomplete
 * drafts also accepts values below their minimums until then, and its
 * answer lists what publishing still needs (`incomplete`), as it does for
 * a model that needs every language and a record without each public one,
 * which is saved but not published.
 * `locales` sets the record's languages: a list of the project's language
 * codes, or null to follow every language. Without it, the model's
 * `newRecordLocales` decides: every language, or only the primary one.
 * A singleton accepts one record; blocks live inside other records.
 * Values the actor sends must be in languages they may edit; defaults are
 * not theirs, so they are always set. `publish: true` publishes the new
 * record in the same step, as `records.update` does. `sample: true` marks
 * it as sample content, which `samples.delete` removes with the rest: how
 * an agent writes realistic content to try a site with. Samples are made
 * in development only (`development_only` elsewhere). `valuesUpload` and
 * `response` work as in `records.update`.
 */
final readonly class CreateRecord extends RecordOperation implements KeepsJsonObjects, PreparesAhead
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
        private Environment $environment,
        private UploadedValues $uploaded,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'records.create';
    }

    public function describe(): Description
    {
        return new Description(
            'Creates a draft record of a model with values by field API name, inline or as a `valuesUpload`, and returns it. Required fields are checked only when publishing, so a draft may be incomplete; `publish` publishes it in the same step.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'values' => Shape::map('Field values by field API name; the value of each field depends on its type (see https://croon.dev/docs/field-types). Fields left out get their default.', Shape::any('Value of the field, see https://croon.dev/docs/field-types.'))->optional(),
                'valuesUpload' => Shape::string('Instead of `values`: ID of a finished upload started with `purpose: "values"` that holds them as a JSON object. Send long values this way, from a file, rather than retyping them; the upload is read once.')->optional(),
                'locales' => Shape::list('Language codes the record is written in; null follows every language, and when left out the model decides.', Shape::string('Language code of the project, such as `en` or `pt-BR`.'))->nullable()->optional(),
                'publish' => Shape::boolean('True to publish the record once saved. False by default.')->optional(),
                'sample' => Shape::boolean('True to mark the record as sample content, which `samples.delete` removes later: set it on every record written only to try the site with. Development only. False by default.')->optional(),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): CreateRecordInput
    {
        $errors = [];
        $modelId = $input['modelId'] ?? null;
        $values = JsonObjects::members($input['values'] ?? []);
        $upload = $input['valuesUpload'] ?? null;
        $locales = $input['locales'] ?? null;
        $publish = $input['publish'] ?? false;
        $sample = $input['sample'] ?? false;
        $response = RecordResponse::fromInput($input);

        if (! is_string($modelId) || preg_match(Ids::MODEL_PATTERN, $modelId) !== 1) {
            $errors['modelId'] = $modelId === null ? 'required' : 'invalid';
        }

        if (! is_array($values) || ($values !== [] && array_is_list($values))) {
            $errors['values'] = 'invalid';
        }

        if ($upload !== null) {
            if (! is_string($upload) || preg_match('/^' . Upload::ID_PATTERN . '$/D', $upload) !== 1) {
                $errors['valuesUpload'] = 'invalid';
            }

            if (array_key_exists('values', $input)) {
                $errors['values'] = 'exclusive';
            }
        }

        if ($response === null) {
            $errors['response'] = 'invalid';
        }

        if ($locales !== null) {
            $locales = self::localeList($locales);

            if ($locales === null) {
                $errors['locales'] = 'invalid';
            }
        }

        if (! is_bool($publish)) {
            $errors['publish'] = 'invalid';
        }

        if (! is_bool($sample)) {
            $errors['sample'] = 'invalid';
        }

        if ($errors !== [] || ! is_string($modelId) || ! is_array($values) || ! is_bool($publish) || ! is_bool($sample) || $response === null || ($upload !== null && ! is_string($upload))) {
            throw new ValidationFailed($errors);
        }

        return new CreateRecordInput($modelId, $values, array_key_exists('locales', $input), $locales, $publish, $sample, $upload, $response);
    }

    /**
     * Reads the values of `valuesUpload`, a file on disk, before the
     * transaction begins.
     */
    public function prepare(object $input, OperationContext $context): CreateRecordInput
    {
        assert($input instanceof CreateRecordInput);

        return $input->valuesUpload === null ? $input : $input->withValues($this->uploaded->read($input->valuesUpload, $context->actor->id));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateRecordInput);

        if ($input->sample && $this->environment !== Environment::Development) {
            throw new OperationDenied('development_only');
        }

        $schema = $this->schema->load();
        $model = $schema->model($input->modelId)
            ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->modelId));

        self::authorize($context, $model->id, ContentAction::Create);

        if ($input->publish) {
            self::authorize($context, $model->id, ContentAction::Publish);
        }

        $this->assertWritable($model->id);

        if ($model->kind === ModelKind::Block) {
            throw new OperationDenied('block_model');
        }

        self::assertContent($model);

        if ($model->kind === ModelKind::Singleton && $this->records->countForModel($model->id) > 0) {
            throw new OperationDenied('singleton_exists');
        }

        $locales = $this->locales($input, $model, $schema);

        // Languages sent must be ones the actor may edit, as when adding one to a record.
        if ($input->localesSent) {
            $this->assertEditsLocales($context, $model, $input->locales);
        }

        $record = $this->createDraft($model, $schema, $input->values, $locales, self::complete($model, $input->publish), $context, $input->sample);
        $changed = $input->response === RecordResponse::Summary ? $this->changedKeys($model, $schema, [], $record->draft) : null;

        return $input->publish
            ? $this->publishSaved($record, $model, $schema, $context, $input->response, $changed)
            : $this->respondSaved($record, $model, $schema, $context, $input->response, $changed);
    }

    /**
     * The new record's languages: those sent, or else those the model
     * starts its records with.
     *
     * @return non-empty-list<string>|null
     *
     * @throws ValidationFailed `locales: unknown_locale` for a language the project does not have
     */
    private function locales(CreateRecordInput $input, Model $model, Schema $schema): ?array
    {
        if (! $input->localesSent) {
            return $model->newRecordLocales === NewRecordLocales::Primary ? [$schema->primaryLocale()] : null;
        }

        if ($input->locales !== null && array_diff($input->locales, $schema->localeCodes()) !== []) {
            throw new ValidationFailed(['locales' => 'unknown_locale']);
        }

        return RecordLocales::resolve($input->locales, $schema);
    }

    /**
     * A list of distinct language codes, or null when it is not one.
     *
     * @return non-empty-list<string>|null
     */
    private static function localeList(mixed $value): ?array
    {
        $codes = Lists::uniqueStrings($value);

        if ($codes === null || $codes === [] || count($codes) > Locales::MAXIMUM) {
            return null;
        }

        foreach ($codes as $code) {
            if (preg_match(Locales::PATTERN, $code) !== 1) {
                return null;
            }
        }

        return $codes;
    }
}
