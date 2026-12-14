<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\History\Revision;
use Croon\Content\History\RevisionRepository;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Base of the operations on a record's history: they find revisions and
 * their record, with the actor's access to its model, and name who made
 * each revision as records name their editors.
 */
abstract readonly class RevisionOperation extends RecordOperation
{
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
        protected RevisionRepository $revisions,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    /**
     * A revision (`id`), with its record, the record's model, and the
     * schema, once the actor may take `$action` on its model; a revision
     * of a record the actor cannot read answers as missing.
     *
     * @return array{0: Revision, 1: Record, 2: Model, 3: Schema}
     *
     * @throws ResourceNotFound
     * @throws OperationDenied
     */
    protected function loadRevision(string $id, OperationContext $context, ContentAction $action): array
    {
        $revision = $this->revisions->find($id) ?? throw new ResourceNotFound(sprintf('Revision "%s" does not exist.', $id));

        try {
            [$record, $model, $schema] = $this->load($revision->recordId, $context, $action);
        } catch (ResourceNotFound) {
            throw new ResourceNotFound(sprintf('Revision "%s" does not exist.', $id));
        }

        return [$revision, $record, $model, $schema];
    }

    /**
     * Revisions as lists show them, with who made each.
     *
     * @param  list<Revision>  $revisions
     * @return list<array<string, mixed>>
     */
    protected function summaries(array $revisions, OperationContext $context): array
    {
        $names = $this->actors->find(
            array_values(array_filter(array_map(static fn(Revision $revision): ?string => $revision->actorId, $revisions), is_string(...))),
            $context->actor->can(Permission::ManageTokens),
        );

        return array_map(static fn(Revision $revision): array => $revision->summary($names[$revision->actorId ?? ''] ?? null), $revisions);
    }
}
