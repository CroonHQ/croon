<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\LinkedTitles;
use Croon\Content\Query\Condition;
use Croon\Content\Query\Filter;
use Croon\Content\Query\RecordCondition;
use Croon\Content\Query\Sort;
use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordView;
use Croon\Content\RecordWriteRules;
use Croon\Content\Scheduling\SchedulePresenter;
use Croon\Content\TitleSearch;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetKind;
use Croon\Media\AssetPresenter;
use Croon\Media\AssetRepository;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\ReferencesAssets;
use Croon\Schema\Ids;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\Seeders\SeederFiles;
use Croon\Support\Lists;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Pages through the records of a model (`modelId`) for editors, in the
 * model's default order (by their drafts' values, in the primary
 * language), or else most recently changed first: `limit` (1–100, default
 * 50) and `offset`. With `sort`, in that order instead, named as the
 * Content API's `sort` names it (`-price,title`; see `Sort::parse()`),
 * as a person sorts their list by a column without changing the model. With `search` (up to 100 characters), only records
 * whose title holds that text (see `TitleSearch`), as pickers look records
 * up. With `filter`, only records that match every filter, by the drafts'
 * values, as a person filters their list: an object by name, as the
 * Content API's `filter` names fields (see `Condition::parse()`), plus
 * `status`, `createdAt`, and `updatedAt` (see `RecordCondition`); it never
 * changes what sites receive. With `ids` (up to 100 record IDs), only those records of the model,
 * in that order, such as the samples of a conversion report. The model
 * must be readable by the actor (`forbidden`). A model with a preview
 * image adds `previews`: by record ID, the first image of that field in
 * the record's draft (in its primary language, or its first one), as the
 * media library describes assets, or null. With `linked` (up to 50 IDs of
 * the model's `relation` and `relations` fields, as list columns show them)
 * the answer adds `linkedTitles`: by record ID, the draft title of every
 * record those fields link to on this page, as relation chips name it, all
 * read in one query; an empty string for a record without a title, null for
 * one of a model the actor may not read, and no entry for a deleted record.
 * `schedules` says, by record ID, when the records of the page that have a
 * planned publication or unpublication are due, and whether one failed.
 * `hasSamples` says whether the model has any sample record, listed or not,
 * so a list offers to filter by them only then.
 * Those who manage the schema also learn which records of the page are
 * marked as initial data (`initialData`, their IDs), as `records.get`
 * tells them of one.
 */
final readonly class ListRecords extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['fields' => []];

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
        private AssetPresenter $assetPresenter,
        private SchedulePresenter $schedulePresenter,
        private SeederFiles $seeders,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'records.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Pages through the records of a model for editors, by their draft values, optionally searched, filtered, sorted, or limited to given IDs. The model must be readable by the actor.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'limit' => Shape::integer('How many records to return. 50 by default.', 1, 100)->optional(),
                'offset' => Shape::integer('How many records to skip. 0 by default.', 0)->optional(),
                'search' => Shape::string('Only records whose title holds this text; not allowed with `ids`.', 100)->nullable()->optional(),
                'ids' => Shape::list('Only these records of the model, in this order; at most 100, not allowed with `search`, `sort`, or `filter`.', Shape::uuid('ID of a record.'))->nullable()->optional(),
                'sort' => Shape::string('Sort keys as the Content API names them, such as `-price,title` (see https://croon.dev/docs/content-api); not allowed with `ids`.')->nullable()->optional(),
                'filter' => Shape::map('Filters by field API name, as the Content API names them, plus `status`, `createdAt`, `updatedAt`, and `sample` (see https://croon.dev/docs/content-api); not allowed with `ids`.', Shape::any('Condition on the field, see https://croon.dev/docs/content-api.'))->optional(),
                'linked' => Shape::list('IDs of relation fields whose linked records to name in `linkedTitles`; at most 50.', Shape::string('ID of a relation field of the model.'))->optional(),
                ...self::viewShapes(),
            ]),
        );
    }

    public function parse(array $input): ListRecordsInput
    {
        $reader = new Input($input);
        $viewErrors = [];
        $view = RecordView::fromInput($input, $viewErrors);

        if ($viewErrors !== []) {
            throw new ValidationFailed($viewErrors);
        }

        $limit = $reader->int('limit', default: 50, min: 1, max: 100);
        $offset = $reader->int('offset', default: 0, min: 0, max: PHP_INT_MAX);
        $reader->validate();
        $modelId = $input['modelId'] ?? null;

        if (! is_string($modelId) || preg_match(Ids::MODEL_PATTERN, $modelId) !== 1) {
            throw new ValidationFailed(['modelId' => $modelId === null ? 'required' : 'invalid']);
        }

        $search = $input['search'] ?? null;

        if ($search !== null && (! is_string($search) || mb_strlen(trim($search)) > TitleSearch::MAXIMUM_LENGTH)) {
            throw new ValidationFailed(['search' => is_string($search) ? 'too_long' : 'invalid']);
        }

        $search = $search === null || trim($search) === '' ? null : trim($search);
        $ids = $input['ids'] ?? null;

        if ($ids !== null && $search !== null) {
            throw new ValidationFailed(['search' => 'invalid']);
        }

        $sort = $input['sort'] ?? null;

        // Records asked for by ID come in the order asked for.
        if ($sort !== null && (! is_string($sort) || $ids !== null)) {
            throw new ValidationFailed(['sort' => 'invalid']);
        }

        $filter = $input['filter'] ?? [];

        // An object by name; records asked for by ID are those records.
        if (! is_array($filter) || ($filter !== [] && ($ids !== null || array_is_list($filter)))) {
            throw new ValidationFailed(['filter' => 'invalid']);
        }

        if ($ids !== null) {
            $ids = Lists::uniqueStrings($ids);
            $uuid = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

            if ($ids === null || count($ids) > 100 || array_filter($ids, static fn(string $id): bool => preg_match($uuid, $id) !== 1) !== []) {
                throw new ValidationFailed(['ids' => 'invalid']);
            }
        }

        $linked = $input['linked'] ?? [];
        $linked = Lists::uniqueStrings($linked);

        if ($linked === null || count($linked) > 50) {
            throw new ValidationFailed(['linked' => 'invalid']);
        }

        return new ListRecordsInput($modelId, $limit, $offset, $ids, $search, $linked, $sort, $filter, $view);
    }

    protected function reachesForms(): bool
    {
        return true;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ListRecordsInput);
        $schema = $this->schema->load();
        $model = $schema->model($input->modelId)
            ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->modelId));
        self::authorizeModel($context, $model, ContentAction::Read);

        $view = $this->checkedView($input->view, $model);
        $search = $input->search === null ? null : new TitleSearch($this->titleFields($model), $input->search);
        $sorts = Sort::parse($input->sort, $model, $this->types, $schema->primaryLocale());
        $filters = $this->filters($input->filter, $model, $schema);

        $default = Sort::byDefault($model, $this->types, $schema->primaryLocale());

        if ($sorts === [] && $default !== null) {
            $sorts = [$default];
        }

        $records = $input->ids === null ? $this->records->latest($model->id, $input->limit, $input->offset, $search, $sorts, $filters) : [];

        if ($input->ids !== null) {
            $found = $this->records->findMany($input->ids);

            foreach ($input->ids as $id) {
                if (isset($found[$id]) && $found[$id]->modelId === $model->id) {
                    $records[] = $found[$id];
                }
            }
        }

        $answer = [
            'records' => array_map(fn(Record $record): array => $this->presenter->forEditor($record, $model, $schema, $view), $records),
            'total' => $this->records->countForModel($model->id, $search, $filters),
            'hasSamples' => $this->records->hasSamples($model->id),
            'schedules' => (object) $this->schedulePresenter->forList(array_map(static fn(Record $record): string => $record->id, $records)),
            ...($context->actor->can(Permission::ManageSchema)
                ? ['initialData' => $this->seeders->markedAmong(array_map(static fn(Record $record): string => $record->id, $records))]
                : []),
        ];
        $field = $model->previewImageField === null ? null : $model->field($model->previewImageField);

        if ($field !== null) {
            $answer['previews'] = $this->previews($records, $field, $schema);
        }

        if ($input->linked !== []) {
            $answer['linkedTitles'] = (object) (new LinkedTitles($this->records, $this->types))->of(
                $records,
                $this->relationFields($model, $input->linked),
                $schema,
                $context->actor->access->scope,
            );
        }

        return $answer;
    }

    /**
     * The preview of each record: the first asset of `$field` in its draft
     * that exists and is an image, in the editor's form, or null; an
     * object even when empty, so its JSON is always one.
     *
     * @param  list<Record>  $records
     */
    private function previews(array $records, Field $field, Schema $schema): object
    {
        $type = $this->types->find($field->type);
        $candidates = [];

        foreach ($records as $record) {
            $value = $record->draft[$field->id] ?? null;

            if ($field->localized) {
                $codes = RecordLocales::codes($record->draftLocales, $schema);
                $byLocale = is_array($value) ? $value : [];
                $value = $byLocale[RecordLocales::fallback($record->draftLocales, $schema) ?? $codes[0]] ?? null;
            }

            $candidates[$record->id] = $type instanceof ReferencesAssets && $value !== null ? $type->assetIds($value, $field->settings) : [];
        }

        $found = $this->assets->findMany(array_values(array_unique(array_merge([], ...array_values($candidates)))));
        $previews = [];

        foreach ($candidates as $recordId => $ids) {
            $previews[$recordId] = null;

            foreach ($ids as $id) {
                if (isset($found[$id]) && $found[$id]->kind === AssetKind::Image) {
                    $previews[$recordId] = $this->assetPresenter->forEditor($found[$id]);

                    break;
                }
            }
        }

        return (object) $previews;
    }

    /**
     * The filters of `filter`: a record's status, dates, and whether it is
     * a sample (`RecordCondition`), which only the panel's list offers, and field
     * values as the Content API filters them (`Condition::parse()`), in the
     * primary language for translated fields, as the list shows them. A
     * field named like a record date is filtered as the date, as `sort`
     * reads it; one named `sample`, a name fields may have, as the field.
     *
     * @param  array<array-key, mixed>  $filter
     * @return list<Filter>
     *
     * @throws ValidationFailed `filter.{name}`: `unknown` or `invalid`
     */
    private function filters(array $filter, Model $model, Schema $schema): array
    {
        $filters = [];
        $errors = [];
        $fields = [];

        foreach ($filter as $name => $value) {
            $name = (string) $name;
            $ofRecord = $name === RecordCondition::STATUS
                || isset(RecordCondition::DATES[$name])
                || ($name === RecordCondition::SAMPLE && ! in_array($name, array_column($model->fields, 'apiKey'), true));

            if (! $ofRecord) {
                $fields[$name] = $value;

                continue;
            }

            $condition = RecordCondition::parse($name, $value);

            if ($condition === null) {
                $errors["filter.{$name}"] = 'invalid';
            } else {
                $filters[] = $condition;
            }
        }

        try {
            $filters = [...$filters, ...Condition::parse($fields, $model, $this->types, $schema->primaryLocale())];
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $filters;
    }

    /**
     * The relation fields of `$model` with these IDs.
     *
     * @param  list<string>  $ids
     * @return list<Field>
     *
     * @throws ValidationFailed `linked: invalid` for any other field
     */
    private function relationFields(Model $model, array $ids): array
    {
        $fields = [];

        foreach ($ids as $id) {
            $field = $model->field($id);

            if ($field === null || ! in_array($field->type, ['relation', 'relations'], true)) {
                throw new ValidationFailed(['linked' => 'invalid']);
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * The fields records are named after, as the panel names them: the
     * model's title field, or else its text fields.
     *
     * @return list<string>
     */
    private function titleFields(Model $model): array
    {
        if ($model->titleField !== null) {
            return [$model->titleField];
        }

        return array_values(array_map(
            static fn(Field $field): string => $field->id,
            array_filter($model->fields, static fn(Field $field): bool => $field->type === 'text'),
        ));
    }
}
