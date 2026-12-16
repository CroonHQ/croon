<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Jobs\SchemaApplyJob;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Starts applying the pending changes of the schema files: `hash` is the
 * files' hash the person or deployment reviewed (`schema.changes`), and
 * nothing starts when the files hold another one now. It creates a job that
 * first checks which records the changes leave invalid and what the
 * pending migrations would do to records; nothing is applied
 * until it is confirmed (`jobs.confirm`, with a backup outside
 * development) and `jobs.run` applies it. Invalid files are refused first,
 * with their errors and lines, so a deployment learns why instead of that
 * its hash is wrong. It works on locked installations
 * too: applying is how they change.
 */
final readonly class ApplySchema implements Operation
{
    public function __construct(private SchemaApplyJob $applying) {}

    public function name(): string
    {
        return 'schema.apply';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts applying the pending changes of the schema files and returns the job that first checks their effect on records; nothing is applied until `jobs.confirm` and `jobs.run`. Refused with `files_invalid` (and the `schemaErrors` with their `schemaErrorLines`) when the files are invalid, whatever the hash, and when the files no longer hold the reviewed hash.',
            Shape::object([
                'hash' => Shape::string('SHA-256 hash of the schema files you reviewed with `schema.changes`, 64 lowercase hexadecimal characters.'),
            ]),
        );
    }

    public function parse(array $input): ApplySchemaInput
    {
        // Read as sent: the files are checked first, so invalid files answer `files_invalid` whatever the hash.
        $hash = $input['hash'] ?? null;

        return new ApplySchemaInput(is_string($hash) ? $hash : '');
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ApplySchemaInput);

        return ['job' => $this->applying->start($input->hash, $context->actor)->toArray()];
    }
}
