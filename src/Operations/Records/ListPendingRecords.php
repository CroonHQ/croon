<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\PendingRecords;
use Croon\Content\Record;
use Croon\Content\RecordTitle;
use Croon\Content\Version;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Ids;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * The records with changes the site does not show yet (see
 * `PendingRecords`), across the collections and singletons the actor may
 * publish, so they can be reviewed and published together: most recently
 * changed first, `limit` (0–100, default 50) at a time from `offset`, or
 * those of one model (`modelId`, which the actor must publish: `forbidden`
 * otherwise). Each comes with its title, model, whether it is new (never
 * published), unpublished (taken off the site and edited since), or
 * changed, and when and by whom it was last changed (API
 * tokens are named only to actors who manage them). `models` counts the
 * pending records of each of those models that has any, and `total` those
 * listed; `limit: 0` asks for the counts alone, in one query, as the top
 * bar does.
 */
final readonly class ListPendingRecords implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private PendingRecords $pending,
        private ActorNames $actors,
    ) {}

    public function name(): string
    {
        return 'records.pending';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the records with changes the site does not show yet, across the models the actor may publish, most recently changed first, with counts per model. A `limit` of 0 returns the counts alone.',
            Shape::object([
                'limit' => Shape::integer('How many records to return; 0 asks only for the counts. 50 by default.', 0, 100)->optional(),
                'offset' => Shape::integer('How many records to skip. 0 by default.', 0)->optional(),
                'modelId' => Shape::string('ID of one model to list alone, which the actor must be able to publish.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): PendingRecordsInput
    {
        $reader = new Input($input);
        $limit = $reader->int('limit', default: 50, min: 0, max: 100);
        $offset = $reader->int('offset', default: 0, min: 0, max: PHP_INT_MAX);
        $reader->validate();
        $modelId = $input['modelId'] ?? null;

        if ($modelId !== null && (! is_string($modelId) || preg_match(Ids::MODEL_PATTERN, $modelId) !== 1)) {
            throw new ValidationFailed(['modelId' => 'invalid']);
        }

        return new PendingRecordsInput($limit, $offset, $modelId);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PendingRecordsInput);
        $schema = $this->schema->load();
        $publishable = [];

        foreach ($schema->models() as $model) {
            if ($model->kind->holdsContent() && $context->actor->access->scope->allows($model->id, ContentAction::Publish)) {
                $publishable[$model->id] = $model;
            }
        }

        if ($input->modelId !== null) {
            $schema->model($input->modelId) ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->modelId));

            if (! isset($publishable[$input->modelId])) {
                throw new OperationDenied('forbidden');
            }
        }

        $counts = $this->pending->counts(array_keys($publishable));
        $listed = $input->modelId === null ? array_keys($publishable) : [$input->modelId];
        $records = $this->pending->page($listed, $input->limit, $input->offset);
        $editors = $this->actors->find(
            array_values(array_filter(array_map(static fn(Record $record): ?string => $record->updatedBy, $records), is_string(...))),
            $context->actor->can(Permission::ManageTokens),
        );
        $rows = [];

        foreach ($records as $record) {
            $model = $publishable[$record->modelId];
            $rows[] = [
                'id' => $record->id,
                'model' => $model->apiKey,
                'modelId' => $model->id,
                'title' => RecordTitle::of($record, $model, $schema),
                'status' => match (true) {
                    $record->published !== null => 'changed',
                    $record->firstPublishedAt !== null => 'unpublished',
                    default => 'draft',
                },
                'updatedAt' => $record->dates(Version::Draft)['updatedAt'],
                'updatedBy' => $editors[$record->updatedBy ?? ''] ?? null,
            ];
        }

        return [
            'records' => $rows,
            'total' => array_sum(array_intersect_key($counts, array_flip($listed))),
            'models' => array_values(array_map(
                static fn(Model $model): array => ['id' => $model->id, 'pending' => $counts[$model->id]],
                array_filter($publishable, static fn(Model $model): bool => isset($counts[$model->id])),
            )),
        ];
    }
}
