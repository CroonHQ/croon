<?php

declare(strict_types=1);

namespace Croon\Operations\Seeders;

use Croon\Auth\Permission;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Seeders\SeederWriter;
use Croon\Validation\Input;

/**
 * Base of the operations on production seeders: marking a record as
 * initial data is a structural action, so it needs `schema.manage`, and,
 * like an edit of the schema, open schema editing and no changes pending
 * (see `SeederWriter`). A record of a model the actor cannot read is
 * answered as missing, as record operations answer it, so marking never
 * reveals whether one exists.
 */
abstract readonly class SeederOperation implements Operation
{
    public function __construct(
        protected SeederWriter $seeders,
        private RecordRepository $records,
        private LiveSchema $schema,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function parse(array $input): SeederInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('recordId');
        $reader->validate();

        return new SeederInput((string) $id);
    }

    /**
     * The record, if this installation has it and the actor reads its
     * model.
     *
     * @throws ResourceNotFound for a record of a model the actor cannot read
     */
    protected function find(SeederInput $input, OperationContext $context): ?Record
    {
        $record = $this->records->find($input->recordId);

        if ($record !== null && ! $context->actor->access->scope->reads($record->modelId)) {
            throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $input->recordId));
        }

        return $record;
    }

    /**
     * The record and its model, which must exist and be readable.
     *
     * @return array{0: Record, 1: Model}
     *
     * @throws ResourceNotFound
     */
    protected function load(SeederInput $input, OperationContext $context): array
    {
        $record = $this->find($input, $context)
            ?? throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $input->recordId));
        $model = $this->schema->load()->model($record->modelId)
            ?? throw new ResourceNotFound(sprintf('The model of record "%s" no longer exists.', $input->recordId));

        return [$record, $model];
    }
}
