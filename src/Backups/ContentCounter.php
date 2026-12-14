<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Database\Connection;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\SchemaInvalid;

/**
 * How many models (blocks aside) and records the installation has, kept
 * with each backup, so people tell backups apart by what they hold and see
 * what restoring one would change.
 */
final readonly class ContentCounter
{
    public function __construct(
        private LiveSchema $schema,
        private Connection $connection,
    ) {}

    /**
     * Null when the schema cannot be read: a backup is made all the same.
     */
    public function count(): ?ContentCount
    {
        try {
            $models = array_filter($this->schema->load()->models(), static fn(Model $model): bool => $model->kind !== ModelKind::Block);
        } catch (SchemaInvalid) {
            return null;
        }

        $records = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->connection->table('records'));

        return new ContentCount(count($models), is_numeric($records) ? (int) $records : 0);
    }
}
