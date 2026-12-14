<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaState;
use Croon\Schema\Seeders\PendingSeeders;

/**
 * Where this installation runs, whether it may edit the schema, whether the
 * schema files are valid, and whether the database reflects them (`inSync`)
 * or changes from a deployment are pending. `baseline` is `unknown` when
 * no snapshot of the applied schema reads, so the files are the live
 * schema (see `LiveSchema`) and their errors stop it. `seeders` counts the
 * production seeders not run here yet (see `PendingSeeders`), pending
 * even when the files are in sync; a seeder file that does not read makes
 * the files invalid, as `schema.changes` says.
 */
final readonly class GetSchemaStatus implements Operation
{
    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private Environment $environment,
        private SchemaEditing $editing,
        private PendingSeeders $seeders,
    ) {}

    public function name(): string
    {
        return 'schema.status';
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
            'Says where this installation runs, whether schema editing is open, whether the schema files are valid, and whether the database is in sync with them or changes are pending.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $applied = $this->state->appliedHash();
        $status = [
            'environment' => $this->environment->value,
            'schemaEditing' => $this->editing->value,
            'editable' => $this->editing === SchemaEditing::Open,
            'appliedHash' => $applied,
            'baseline' => $applied === null || $this->files->applied($this->state) !== null ? 'known' : 'unknown',
        ];

        try {
            $schema = $this->files->load();
        } catch (SchemaInvalid $exception) {
            return $status + ['valid' => false, 'errors' => $exception->errors, 'errorLines' => (object) $exception->lines, 'hash' => null, 'inSync' => false, 'seeders' => 0];
        }

        $seeders = $this->seeders->count();

        return $status + [
            'valid' => $seeders['errors'] === [],
            'errors' => (object) $seeders['errors'],
            'errorLines' => (object) [],
            'hash' => $schema->hash(),
            'inSync' => $this->state->inSync($schema),
            'seeders' => $seeders['count'],
        ];
    }
}
