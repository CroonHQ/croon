<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\PendingChanges;

/**
 * The changes the schema files hold that the database has not applied
 * (after a pull or an upload), so developers see what applying them would
 * do, with the migrations not run here yet and which change each covers
 * (see `PendingChanges`). It changes no data, so it runs on locked
 * installations and for read-only tokens too; when the applied schema of an older installation
 * is not known, `baseline` is `unknown` and no change is listed. The one
 * write it may make is derived state: the first time, an installation
 * from before snapshots records its applied files, which its applied hash
 * already named (see `PendingChanges`).
 */
final readonly class ListSchemaChanges implements Operation
{
    public function __construct(private PendingChanges $pending) {}

    public function name(): string
    {
        return 'schema.changes';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the changes the schema files hold that the database has not applied yet, with the pending migrations; the hash it returns is what `schema.apply` takes. Changes no content.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $found = $this->pending->find();

        return ['errors' => (object) $found['errors'], 'errorLines' => (object) $found['errorLines']] + $found;
    }
}
