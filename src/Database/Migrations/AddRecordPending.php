<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Content\Record;
use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Whether each record has changes the site does not show yet (`pending`),
 * indexed with its model and last change, so pending changes are listed
 * and counted without comparing versions. Drafts never published are
 * pending. Of the published records, only those whose two versions are
 * stored differently (compared byte by byte, also on MySQL) are read, a
 * batch at a time: those are the records with changes, so the backfill
 * reads little more than what is pending. Their languages are compared as
 * stored, since a migration does not read the schema; the next write or
 * change of the project's languages stores them as the schema reads them.
 */
final readonly class AddRecordPending implements Migration
{
    private const int BATCH = 200;

    public function id(): string
    {
        return '2026_11_17_000019_add_record_pending';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'pending', 'SMALLINT NOT NULL DEFAULT 0');
        $connection->createIndex('records_pending', 'records', ['model_id', 'pending', 'updated_at']);

        $table = $connection->table('records');
        $binary = $connection->binaryCollation();
        $connection->execute("UPDATE {$table} SET pending = CASE WHEN published IS NULL THEN 1 ELSE 0 END");
        $after = '';

        do {
            $rows = $connection->fetchAll(
                "SELECT * FROM {$table} WHERE published IS NOT NULL"
                . " AND (published{$binary} <> draft{$binary} OR COALESCE(published_locales, ''){$binary} <> COALESCE(draft_locales, ''){$binary})"
                . ' AND id > :after ORDER BY id LIMIT ' . self::BATCH,
                ['after' => $after],
            );

            foreach ($rows as $row) {
                $record = Record::fromRow($row);
                $after = $record->id;

                if (! Record::sameValues($record->draft, $record->published ?? []) || $record->draftLocales !== $record->publishedLocales) {
                    $connection->execute("UPDATE {$table} SET pending = 1 WHERE id = :id", ['id' => $record->id]);
                }
            }
        } while (count($rows) === self::BATCH);
    }
}
