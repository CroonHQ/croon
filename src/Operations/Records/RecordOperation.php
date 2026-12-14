<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Content\RecordPresenter;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordView;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Content\Version;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Operations\AgentDefaults;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Locales;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\Lists;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Base of the content operations: they need the content permission and read
 * the schema to check values against their model. Those that also read
 * and delete what visitors send with forms (`reachesForms()`) ask instead,
 * by the model's kind, for the content permission or the forms one. The actor's content scope
 * decides which models they reach and what they may do there, and the
 * record write rules which values and languages they may change. Writes
 * wait while the model's values are being converted to a new field type.
 * Operations on one record answer with it and who created and last edited
 * it.
 */
abstract readonly class RecordOperation implements AgentDefaults
{
    /**
     * What an agent's call gets when it leaves it out (see
     * `AgentDefaults`): none, unless the operation answers a long record.
     *
     * @var array<string, mixed>
     */
    protected const array AGENT_DEFAULTS = [];

    private const string UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    protected RecordPresenter $presenter;

    public function __construct(
        protected LiveSchema $schema,
        protected RecordRepository $records,
        protected RecordValues $values,
        protected FieldTypes $types,
        protected UniqueValues $unique,
        private ConvertingModels $converting,
        protected ActorNames $actors,
        protected AssetRepository $assets,
        protected RecordWriteRules $rules,
    ) {
        $this->presenter = new RecordPresenter($types);
    }

    public function agentDefaults(): array
    {
        return static::AGENT_DEFAULTS;
    }

    public function permission(): ?Permission
    {
        return $this->reachesForms() ? null : Permission::ManageContent;
    }

    /**
     * Whether the operation also reads or deletes the records of forms,
     * their submissions: it then names no permission for the engine to
     * check, and checks the content or the forms permission itself, once
     * it knows the model (`authorizeModel()`).
     */
    protected function reachesForms(): bool
    {
        return false;
    }

    public function changesData(): bool
    {
        return true;
    }

    /**
     * The input that chooses what a save answers (see `RecordResponse`).
     */
    protected static function responseShape(): Shape
    {
        return Shape::enum('`record` (the admin API\'s default) answers the whole record, every language of both versions; `summary` answers it without its values, and a call that changes values adds `changed`, the keys it changed (`title.en`): ask for it when you do not need the values back.', array_column(RecordResponse::cases(), 'value'))->optional();
    }

    /**
     * The inputs that choose the part of a record a reader gets (see
     * `RecordView`).
     *
     * @return array<string, Shape>
     */
    protected static function viewShapes(): array
    {
        return [
            'versions' => Shape::enum('`both` (the admin API\'s default) answers the draft and the published version; `draft` or `published` only that one.', [RecordView::BOTH, RecordView::DRAFT, RecordView::PUBLISHED])->optional(),
            'fields' => Shape::list('Only the values of these fields, by API name; an empty list answers no values. With it, each record also has its `title`.', Shape::string('API name of a field of the model.'))->optional(),
            'locales' => Shape::list('Only these languages of translated values, such as `["ca"]`; other values are answered whole.', Shape::string('Language code, such as `en` or `pt-BR`.'))->optional(),
        ];
    }

    /**
     * `$view` once each of its fields is one of the model's.
     *
     * @throws ValidationFailed `fields.N: unknown`
     */
    protected function checkedView(RecordView $view, Model $model): RecordView
    {
        $known = array_map(static fn(Field $field): string => $field->apiKey, $model->fields);
        $errors = [];

        foreach ($view->fields ?? [] as $index => $apiKey) {
            if (! in_array($apiKey, $known, true)) {
                $errors["fields.{$index}"] = 'unknown';
            }
        }

        return $errors === [] ? $view : throw new ValidationFailed($errors);
    }

    /**
     * Parses input that names one record: `id`, and with `$response` what
     * to answer (`response`, see `RecordResponse`), with `$view` the part
     * of the record to answer (see `RecordView`), and with `$version` the
     * version of the draft a change was made from, required when true and
     * optional when false (see `version()`).
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    protected static function recordId(array $input, bool $response = false, bool $view = false, ?bool $version = null): RecordIdInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $answer = $response ? RecordResponse::fromInput($input) : RecordResponse::Record;
        $parts = $view ? RecordView::fromInput($input, $errors) : new RecordView();
        $from = $version === null ? null : self::version($input, $version, $errors);

        if ($answer === null) {
            $errors['response'] = 'invalid';
        }

        if ($errors !== [] || $answer === null) {
            throw new ValidationFailed($errors);
        }

        return new RecordIdInput((string) $id, $answer, $parts, $from);
    }

    /**
     * Parses input that names several records: `ids`, each once, up to
     * `$maximum`.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    protected static function recordIds(array $input, int $maximum): RecordIdsInput
    {
        $ids = $input['ids'] ?? null;

        if ($ids === null) {
            throw new ValidationFailed(['ids' => 'required']);
        }

        $ids = Lists::uniqueStrings($ids);

        if ($ids === null || $ids === [] || array_filter($ids, static fn(string $id): bool => preg_match(self::UUID, $id) !== 1) !== []) {
            throw new ValidationFailed(['ids' => 'invalid']);
        }

        if (count($ids) > $maximum) {
            throw new ValidationFailed(['ids' => 'too_many']);
        }

        return new RecordIdsInput($ids);
    }

    /**
     * Parses input that names a language of one record: `id`, `locale`,
     * `response`, the draft's `version` (see `version()`), and with
     * `$copyFrom`, an optional `copyFrom` language.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    protected static function recordLocale(array $input, bool $copyFrom = false): RecordLocaleInput
    {
        $response = RecordResponse::fromInput($input);
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];
        $locale = $input['locale'] ?? null;
        $source = $copyFrom ? $input['copyFrom'] ?? null : null;
        $version = self::version($input, true, $errors);

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        if (! is_string($locale) || preg_match(Locales::PATTERN, $locale) !== 1) {
            $errors['locale'] = $locale === null ? 'required' : 'invalid';
        }

        if ($source !== null && (! is_string($source) || preg_match(Locales::PATTERN, $source) !== 1)) {
            $errors['copyFrom'] = 'invalid';
        }

        if ($response === null) {
            $errors['response'] = 'invalid';
        }

        if ($errors !== [] || ! is_string($locale) || ($source !== null && ! is_string($source)) || $response === null || $version === null) {
            throw new ValidationFailed($errors);
        }

        return new RecordLocaleInput((string) $id, $locale, $version, $source, $response);
    }

    /**
     * Refuses an actor without `content.manage`, for an operation that
     * asks for another permission (`permission()` names one) and still
     * writes or reads content: a role without the content permission has
     * no content scope of its own, so the scope alone would let it through.
     *
     * @throws OperationDenied `forbidden`
     */
    protected static function assertManagesContent(OperationContext $context): void
    {
        if (! $context->actor->can(Permission::ManageContent)) {
            throw new OperationDenied('forbidden');
        }
    }

    /**
     * Refuses an action on the records of a model outside the actor's
     * content scope.
     *
     * @throws OperationDenied `forbidden`
     */
    protected static function authorize(OperationContext $context, string $modelId, ContentAction $action): void
    {
        if (! $context->actor->access->scope->allows($modelId, $action)) {
            throw new OperationDenied('forbidden');
        }
    }

    /**
     * Refuses an action on the records of `$model` the actor may not take:
     * on a form's, without the forms permission or outside the forms the
     * role reaches; on any other's, without the content permission or
     * outside its content scope.
     *
     * @throws OperationDenied `forbidden`
     */
    protected static function authorizeModel(OperationContext $context, Model $model, ContentAction $action): void
    {
        if (! self::allowsModel($context, $model, $action)) {
            throw new OperationDenied('forbidden');
        }
    }

    private static function allowsModel(OperationContext $context, Model $model, ContentAction $action): bool
    {
        $actor = $context->actor;
        $scope = $actor->access->scope;

        return $model->kind->holdsSubmissions()
            ? $actor->can(Permission::ManageForms) && $scope->allowsForm($model->id, $action)
            : $actor->can(Permission::ManageContent) && $scope->allows($model->id, $action);
    }

    /**
     * Reads `version`, the version of the record's draft a change was made
     * from (`meta.version` of the record as it was read), into `$errors`
     * when it is not a positive whole number, or missing while
     * `$required`.
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $errors
     */
    protected static function version(array $input, bool $required, array &$errors): ?int
    {
        $version = $input['version'] ?? null;

        if ($version === null) {
            if ($required) {
                $errors['version'] = 'required';
            }

            return null;
        }

        if (! is_int($version) || $version < 1) {
            $errors['version'] = 'invalid';

            return null;
        }

        return $version;
    }

    /**
     * The shape of `version` in an operation's description.
     */
    protected static function versionShape(bool $required): Shape
    {
        $shape = Shape::integer('The version of the draft this change was made from: `meta.version` of the record as it was read. When the draft changed since, the change is refused (`changed`) so nobody\'s work is replaced unseen: read the record again and decide.', 1);

        return $required ? $shape : $shape->optional();
    }

    /**
     * Refuses a change to `$record`'s draft, or deleting it, while someone
     * else holds it (a record write guard, such as Pro's edit locks; 409
     * `locked`, with `holder`), or when it was made from an older draft
     * than the stored one (409 `changed`, with the stored `version`, when it
     * changed, and who changed it as `updatedBy`, `{type, name}` as
     * `editors` gives it). Without `$version` only the guards are asked.
     *
     * @throws OperationConflict
     */
    protected function assertCurrent(Record $record, ?int $version, OperationContext $context): void
    {
        $holder = $this->rules->holder($context->actor, $record->id, $context->services(...));

        if ($holder !== null) {
            throw new OperationConflict('locked', ['holder' => ['id' => $holder->id, 'name' => $holder->name]]);
        }

        if ($version === null || $version === $record->version) {
            return;
        }

        $actors = $record->updatedBy === null ? [] : $this->actors->find([$record->updatedBy], $context->actor->can(Permission::ManageTokens));

        throw new OperationConflict('changed', [
            'version' => $record->version,
            'updatedAt' => $record->dates(Version::Draft)['updatedAt'],
            'updatedBy' => $actors[$record->updatedBy ?? ''] ?? null,
        ]);
    }

    /**
     * Refuses a language the record write rules keep the actor from
     * adding to a record of `$model` or removing from it (`$key`); null
     * stands for following every language.
     *
     * @throws ValidationFailed `$key: forbidden`
     */
    protected function assertEditsLocale(OperationContext $context, Model $model, ?string $locale, string $key = 'locale'): void
    {
        if (! $this->rules->allowsLocale($context->actor, $model, $locale)) {
            throw new ValidationFailed([$key => 'forbidden']);
        }
    }

    /**
     * Refuses the languages of a new record of `$model` that the record
     * write rules keep the actor from writing it in: `locales: forbidden`
     * for every language (null) unless they edit them all, else
     * `locales.N` for each one of the list.
     *
     * @param  list<string>|null  $locales
     *
     * @throws ValidationFailed
     */
    protected function assertEditsLocales(OperationContext $context, Model $model, ?array $locales): void
    {
        if ($locales === null) {
            $this->assertEditsLocale($context, $model, null, 'locales');

            return;
        }

        $errors = [];

        foreach ($locales as $index => $code) {
            if (! $this->rules->allowsLocale($context->actor, $model, $code)) {
                $errors["locales.{$index}"] = 'forbidden';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * Refuses changes to values the record write rules keep the actor
     * from making: a translated value (`apiName.locale`), or a value every
     * language shares (`apiName`), such as one outside the languages of
     * their role. Each field changed inside the value's blocks is asked
     * about too, with its block model, and refused under the value's key.
     * Values of languages the record is not written in (or the project no
     * longer has) are not the actor's changes: saving drops them by
     * itself.
     *
     * @param  array<string, mixed>  $before  stored values before the change
     * @param  array<string, mixed>  $after  stored values after it
     * @param  list<string>  $locales  the record's languages
     *
     * @throws ValidationFailed `forbidden`
     */
    protected function checkWriteRules(OperationContext $context, Model $model, Schema $schema, array $before, array $after, array $locales): void
    {
        $errors = [];

        foreach ($this->values->changes($model, $schema, $before, $after) as $change) {
            if ($change['locale'] !== null && ! in_array($change['locale'], $locales, true)) {
                continue;
            }

            if (! $this->rules->allowsValue($context->actor, $change['model'], $change['field'], $change['locale'])) {
                $errors[$change['key']] = 'forbidden';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * Records of a model whose values are being converted are not written
     * until the conversion ends: a value saved meanwhile could be in the
     * shape of either type. A write while a conversion is checked makes the
     * check stale.
     *
     * @throws OperationConflict `converting`
     */
    protected function assertWritable(string $modelId): void
    {
        $this->converting->beforeWrite($modelId);
    }

    /**
     * The record with its model and the schema, once the actor may take
     * `$action` on its model; any action but reading is a write, refused
     * while the model is being converted. A form's submissions are only
     * read and deleted (see `assertContent()`). Operations on several
     * records pass the schema they read once.
     *
     * @return array{0: Record, 1: Model, 2: Schema}
     *
     * @throws ResourceNotFound
     * @throws OperationDenied
     * @throws OperationConflict
     */
    protected function load(string $id, OperationContext $context, ContentAction $action, ?Schema $schema = null): array
    {
        $record = $this->records->find($id) ?? throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $id));
        $schema ??= $this->schema->load();
        $model = $schema->model($record->modelId)
            ?? throw new ResourceNotFound(sprintf('The model of record "%s" no longer exists.', $id));

        // A record of a model the actor cannot read is answered as missing, so its existence is never revealed.
        if (! self::allowsModel($context, $model, ContentAction::Read)) {
            throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $id));
        }

        self::authorizeModel($context, $model, $action);

        if ($action !== ContentAction::Read && $action !== ContentAction::Delete) {
            self::assertContent($model);
        }

        if ($action !== ContentAction::Read) {
            $this->assertWritable($record->modelId);
        }

        return [$record, $model, $schema];
    }

    /**
     * Refuses to write a record of a form other than by deleting it: its
     * records are what visitors sent, created only through a form's
     * public endpoint, and never edited, published, or scheduled.
     *
     * @throws OperationDenied `form_records`
     */
    protected static function assertContent(Model $model): void
    {
        if ($model->kind->holdsSubmissions()) {
            throw new OperationDenied('form_records');
        }
    }

    /**
     * The answer of an operation on one record: the record for editors, and
     * `editors`, who created it and who last edited it (`{type, name}`, or
     * null once they no longer exist). API tokens are named only to actors
     * who manage them. `$view` keeps part of the record's values (see
     * `RecordView`). A summary (`RecordResponse::Summary`) is the record
     * alone, without `draft` and `published`, for an agent whose context a
     * long record would fill.
     *
     * @return array<string, mixed>
     */
    protected function respond(Record $record, Model $model, Schema $schema, OperationContext $context, RecordResponse $response = RecordResponse::Record, RecordView $view = new RecordView()): array
    {
        if ($response === RecordResponse::Summary) {
            $summary = $this->presenter->forEditor($record, $model, $schema);
            unset($summary['draft'], $summary['published']);

            return ['record' => $summary];
        }

        $actors = $this->actors->find(
            array_values(array_filter([$record->createdBy, $record->updatedBy], is_string(...))),
            $context->actor->can(Permission::ManageTokens),
        );

        return [
            'record' => $this->presenter->forEditor($record, $model, $schema, $view),
            'editors' => [
                'createdBy' => $actors[$record->createdBy ?? ''] ?? null,
                'updatedBy' => $actors[$record->updatedBy ?? ''] ?? null,
            ],
        ];
    }

    /**
     * What a record's draft lacks before it can be published: a model that
     * needs every language needs each public one (`locales.{code}:
     * required`), every required field needs a value, a translated one in
     * every public language of the record. Hidden languages are being
     * prepared, so they may still be empty, and languages the record is not
     * written in are not asked for. Drafts of a model that saves incomplete
     * drafts must also be finished (`too_short`, `too_few`) in those
     * languages.
     *
     * @return array<string, string> codes by `locales.{code}`, API name, or `apiName.locale`
     */
    protected function missingToPublish(Record $record, Model $model, Schema $schema): array
    {
        $locales = array_values(array_intersect(RecordLocales::codes($record->draftLocales, $schema), $schema->publicLocaleCodes()));
        $missing = self::missingLocales($model, $schema, $record->draftLocales) + $this->values->missingRequired($model, $schema, $locales, $record->draft);

        return $model->incompleteDrafts ? $missing + $this->values->incomplete($model, $schema, $locales, $record->draft) : $missing;
    }

    /**
     * Publishes a loaded record's draft once nothing it needs is missing:
     * the one path of `records.publish` and `records.publishMany`, so both
     * check, write, and notify alike. The caller checked the publish action.
     *
     * @throws ValidationFailed what publishing still needs, as `missingToPublish()` lists it
     */
    protected function publishDraft(Record $record, Model $model, Schema $schema, OperationContext $context): Record
    {
        $missing = $this->missingToPublish($record, $model, $schema);

        if ($missing !== []) {
            throw new ValidationFailed($missing);
        }

        return $this->records->publish($record, $model, $schema, $context->actor->id);
    }

    /**
     * Whether saving checks values as finished content: always, except
     * drafts of a model that saves incomplete drafts. A save that publishes
     * too is checked in full.
     */
    protected static function complete(Model $model, bool $publish): bool
    {
        return ! $model->incompleteDrafts || $publish;
    }

    /**
     * The public languages a record of a model that needs every language is
     * not written in, which publishing needs; hidden languages are being
     * prepared, so they are not asked for. A record that follows every
     * language (null) has them all.
     *
     * @param  list<string>|null  $locales  the record's languages, as stored
     * @return array<string, string> `required` by `locales.{code}`
     */
    private static function missingLocales(Model $model, Schema $schema, ?array $locales): array
    {
        if (! $model->allLocalesRequired) {
            return [];
        }

        $missing = array_values(array_diff($schema->publicLocaleCodes(), RecordLocales::codes($locales, $schema)));

        return array_fill_keys(array_map(static fn(string $code): string => "locales.{$code}", $missing), 'required');
    }

    /**
     * The answer of a draft save: the record, and for a model that saves
     * incomplete drafts or needs every language, what publishing still
     * needs (`incomplete`, as the errors of `records.publish`) when
     * anything is missing, so editors see it before they publish. A
     * summary (`RecordResponse::Summary`) answers the record without its
     * values, and `changed`, the keys of the values the save changed.
     *
     * @param  list<string>|null  $changed  as `changedKeys()` lists them, or null for a save that does not list them
     * @return array<string, mixed>
     */
    protected function respondSaved(Record $saved, Model $model, Schema $schema, OperationContext $context, RecordResponse $response = RecordResponse::Record, ?array $changed = null): array
    {
        $missing = $model->incompleteDrafts || $model->allLocalesRequired ? $this->missingToPublish($saved, $model, $schema) : [];

        return [...$this->answer($saved, $model, $schema, $context, $response, $changed), ...($missing === [] ? [] : ['incomplete' => $missing])];
    }

    /**
     * The answer of a save that asked to publish too: the record published
     * when nothing required is missing, or else the saved draft with
     * `publishErrors`, what publishing still needs. The draft is kept either
     * way, so nothing typed is lost; the caller checked the publish action.
     * A summary answers as `respondSaved()` does.
     *
     * @param  list<string>|null  $changed  as `changedKeys()` lists them
     * @return array<string, mixed>
     */
    protected function publishSaved(Record $saved, Model $model, Schema $schema, OperationContext $context, RecordResponse $response = RecordResponse::Record, ?array $changed = null): array
    {
        $missing = $this->missingToPublish($saved, $model, $schema);

        if ($missing !== []) {
            return [...$this->answer($saved, $model, $schema, $context, $response, $changed), 'publishErrors' => $missing];
        }

        return $this->answer($this->records->publish($saved, $model, $schema, $context->actor->id), $model, $schema, $context, $response, $changed);
    }

    /**
     * The answer of a save (`respond()`), whose summary adds `changed`
     * when the save lists it.
     *
     * @param  list<string>|null  $changed
     * @return array<string, mixed>
     */
    private function answer(Record $record, Model $model, Schema $schema, OperationContext $context, RecordResponse $response, ?array $changed): array
    {
        return $this->respond($record, $model, $schema, $context, $response) + ($response === RecordResponse::Summary && $changed !== null ? ['changed' => $changed] : []);
    }

    /**
     * The keys of the values that differ between two sets of stored values
     * of a record: the API name of a shared field, `apiName.locale` of a
     * translated one, once each, in field order. A change inside blocks
     * counts for the field that holds them.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    protected function changedKeys(Model $model, Schema $schema, array $before, array $after): array
    {
        return array_values(array_unique(array_column($this->values->changes($model, $schema, $before, $after), 'key')));
    }

    /**
     * Saves `$input`, values by API name, to the draft of a loaded record,
     * checked as `records.update` checks them: the one path of every
     * operation that changes a record's values from input, so each checks,
     * saves, and answers alike. The caller checked the edit action, and the
     * publish action when `$publish` is true.
     *
     * @param  array<mixed>  $input  values by API name
     * @return array<string, mixed>
     *
     * @throws ValidationFailed
     */
    protected function saveValues(Record $record, Model $model, Schema $schema, array $input, bool $publish, RecordResponse $response, OperationContext $context): array
    {
        $codes = RecordLocales::codes($record->draftLocales, $schema);
        $values = $this->values->apply($model, $schema, $codes, $input, $record->draft, self::complete($model, $publish));
        $this->checkWriteRules($context, $model, $schema, $record->draft, $values, $codes);
        $sent = array_map(strval(...), array_keys($input));
        $this->checkReferences($model, $schema, $values, $sent, $context, $record->draft);
        $this->checkUnique($model, $values, $record->id, $sent);
        $saved = $this->records->saveDraft($record, $model, $schema, $values, RecordLocales::resolve($record->draftLocales, $schema), $context->actor->id);
        $changed = $response === RecordResponse::Summary ? $this->changedKeys($model, $schema, $record->draft, $saved->draft) : null;

        return $publish
            ? $this->publishSaved($saved, $model, $schema, $context, $response, $changed)
            : $this->respondSaved($saved, $model, $schema, $context, $response, $changed);
    }

    /**
     * Creates a draft of `$model` from values by API name, checked as
     * `records.create` checks them: the one path of every operation that
     * creates records from input, so sample records pass the same rules.
     * The caller checked the create action and that the model takes
     * another record.
     *
     * @param  array<mixed>  $input  values by API name
     * @param  non-empty-list<string>|null  $locales  the record's languages, null to follow every one
     *
     * @throws ValidationFailed
     */
    protected function createDraft(Model $model, Schema $schema, array $input, ?array $locales, bool $complete, OperationContext $context, bool $sample = false): Record
    {
        $codes = RecordLocales::codes($locales, $schema);
        $defaults = $this->values->defaults($model, $codes[0]);
        $values = $this->values->apply($model, $schema, $codes, $input, $defaults, $complete);
        $this->checkWriteRules($context, $model, $schema, $defaults, $values, $codes);
        $this->checkReferences($model, $schema, $values, array_map(strval(...), array_keys($input)), $context);
        $this->checkUnique($model, $values, null);

        return $this->records->create($model, $schema, $values, $locales, $context->actor->id, sample: $sample);
    }

    /**
     * Relations and record links being saved, the fields' own and those
     * inside their blocks, must point at existing records of the models
     * each field allows. Only the fields in `$apiKeys` are checked: a record
     * that was deleted elsewhere must not block unrelated edits. A record
     * newly linked in a model the actor cannot read counts as missing, so
     * linking never reveals whether one exists; records a field already
     * linked stay. Media fields must hold existing assets the field accepts
     * (`invalid_reference`, or the rule's code, such as `kind_not_allowed`);
     * assets a field already linked stay, even if its rules changed since.
     * Errors are keyed by the API name of the field, or by the place of the
     * value inside its blocks (`sections.0.link`).
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  list<string>  $apiKeys
     * @param  array<string, mixed>  $before  stored values before the change
     *
     * @throws ValidationFailed
     */
    protected function checkReferences(Model $model, Schema $schema, array $values, array $apiKeys, OperationContext $context, array $before = []): void
    {
        $errors = [];
        $linked = [];

        foreach ($this->values->references($model, $schema, $before, $apiKeys) as ['field' => $field, 'ids' => $ids]) {
            $linked[$field->id] = [...$linked[$field->id] ?? [], ...$ids];
        }

        foreach ($this->values->references($model, $schema, $values, $apiKeys) as ['field' => $field, 'key' => $key, 'models' => $allowed, 'ids' => $ids]) {
            $found = $this->records->findMany($ids);

            foreach ($ids as $id) {
                $modelId = $found[$id]->modelId ?? null;
                $hidden = $modelId !== null && ! in_array($id, $linked[$field->id] ?? [], true)
                    && ! $context->actor->access->scope->reads($modelId);

                if ($hidden || ! in_array($modelId, $allowed, true)) {
                    $errors[$key] = 'invalid_reference';
                }
            }
        }

        $errors += $this->assetErrors($model, $schema, $values, $before, $apiKeys);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * Problems with the assets newly linked by the fields in `$apiKeys`
     * (and inside their blocks), by API name.
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  array<string, mixed>  $before  stored values before the change
     * @param  list<string>  $apiKeys
     * @return array<string, string>
     */
    private function assetErrors(Model $model, Schema $schema, array $values, array $before, array $apiKeys): array
    {
        $errors = [];
        $linked = [];

        foreach ($this->values->assets($model, $schema, $before, $apiKeys) as ['field' => $field, 'ids' => $ids]) {
            $linked[$field->id] = [...$linked[$field->id] ?? [], ...$ids];
        }

        foreach ($this->values->assets($model, $schema, $values, $apiKeys) as ['field' => $field, 'key' => $key, 'rules' => $rules, 'ids' => $ids]) {
            $ids = array_values(array_diff($ids, $linked[$field->id] ?? []));
            $found = $this->assets->findMany($ids);

            foreach ($ids as $id) {
                $error = isset($found[$id]) ? $rules->check($found[$id]) : 'invalid_reference';

                if ($error !== null) {
                    $errors[$key] = $error;
                }
            }
        }

        return $errors;
    }

    /**
     * Values of unique fields must differ from those of every other record of
     * the model. Only the fields in `$apiKeys` are checked, if given.
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  list<string>|null  $apiKeys
     *
     * @throws ValidationFailed
     */
    protected function checkUnique(Model $model, array $values, ?string $recordId, ?array $apiKeys = null): void
    {
        $clashes = $this->unique->clashes($model, $values, $recordId, $apiKeys);

        if ($clashes !== []) {
            throw new ValidationFailed($clashes);
        }
    }
}
