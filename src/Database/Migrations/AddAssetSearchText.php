<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Support\TextFold;
use JsonException;

/**
 * The media library's search text (`search_text`): an asset's uploaded name
 * and alt texts, folded without case or accents, so a search matches what
 * people wrote and never the language codes of the stored JSON. Filled for
 * assets stored before it existed, a chunk of rows at a time in the order
 * of their IDs, so memory stays flat however large the library is. It
 * reads only the database (no files), so even a large library fills in
 * the one request that migrates; rows already filled are skipped, so the
 * migration is safe to run again after a failure.
 */
final readonly class AddAssetSearchText implements Migration
{
    /**
     * @param  int<1, max>  $chunk  assets read and filled at a time
     */
    public function __construct(
        private int $chunk = 500,
    ) {}

    public function id(): string
    {
        return '2026_11_16_000013_add_asset_search_text';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('assets', 'search_text', $connection->documentType() . ' NULL');
        $table = $connection->table('assets');
        $fold = new TextFold();
        $after = '';

        do {
            $rows = $connection->fetchAll(
                "SELECT id, name, alt FROM {$table} WHERE search_text IS NULL AND id > :after ORDER BY id LIMIT {$this->chunk}",
                ['after' => $after],
            );

            foreach ($rows as $row) {
                $after = is_string($row['id'] ?? null) ? $row['id'] : $after;

                try {
                    $alt = json_decode(is_string($row['alt'] ?? null) ? $row['alt'] : '{}', true, 4, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $alt = [];
                }

                $connection->execute("UPDATE {$table} SET search_text = :text WHERE id = :id", [
                    // As `AssetRepository::searchText()` writes it, kept here as it was when added.
                    'text' => implode("\n", array_map($fold->fold(...), [
                        is_string($row['name'] ?? null) ? $row['name'] : '',
                        ...array_values(array_filter(is_array($alt) ? $alt : [], is_string(...))),
                    ])),
                    'id' => $after,
                ]);
            }
        } while (count($rows) === $this->chunk);
    }
}
