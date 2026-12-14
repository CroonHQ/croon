<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Content\History\RevisionAction;
use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Whether someone other than who made a sample record has changed it
 * since (`sample_edited`): work that removing samples would take. It is
 * stored with the record, so it no longer depends on the revisions a
 * record keeps and travels with content packages. Samples that someone
 * else's saved revision already tells of are marked from their history.
 */
final readonly class AddRecordSampleEdited implements Migration
{
    public function id(): string
    {
        return '2026_11_23_000033_add_record_sample_edited';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'sample_edited', 'SMALLINT NOT NULL DEFAULT 0');

        $records = $connection->table('records');
        $connection->execute(
            "UPDATE {$records} SET sample_edited = 1 WHERE sample = 1 AND EXISTS (SELECT 1 FROM " . $connection->table('record_revisions') . ' v'
            . " WHERE v.record_id = {$records}.id AND v.action = :saved AND v.actor_id <> {$records}.created_by)",
            ['saved' => RevisionAction::Saved->value],
        );
    }
}
