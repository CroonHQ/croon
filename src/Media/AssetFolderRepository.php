<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Database\Connection;

/**
 * Stores the media library's virtual folders in the `asset_folders` table.
 * A library has few folders, so they are read all at once.
 */
final readonly class AssetFolderRepository
{
    public function __construct(private Connection $connection) {}

    /**
     * @return list<AssetFolder>
     */
    public function all(): array
    {
        return array_map(AssetFolder::fromRow(...), $this->connection->fetchAll('SELECT * FROM ' . $this->table() . ' ORDER BY name, id'));
    }

    public function insert(AssetFolder $folder): void
    {
        $this->connection->execute(
            'INSERT INTO ' . $this->table() . ' (id, parent_id, name, created_by, updated_by, created_at, updated_at)'
            . ' VALUES (:id, :parent_id, :name, :created_by, :updated_by, :created_at, :updated_at)',
            [
                'id' => $folder->id,
                'parent_id' => $folder->parentId,
                'name' => $folder->name,
                'created_by' => $folder->createdBy,
                'updated_by' => $folder->updatedBy,
                'created_at' => $folder->createdAt,
                'updated_at' => $folder->updatedAt,
            ],
        );
    }

    public function update(AssetFolder $folder): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET parent_id = :parent_id, name = :name, updated_by = :updated_by, updated_at = :updated_at WHERE id = :id',
            [
                'id' => $folder->id,
                'parent_id' => $folder->parentId,
                'name' => $folder->name,
                'updated_by' => $folder->updatedBy,
                'updated_at' => $folder->updatedAt,
            ],
        );
    }

    /**
     * Takes the lock that makes changes to folders run one at a time, held
     * until the caller's transaction ends: a write to its row, which MySQL
     * locks for the transaction and SQLite turns into the database's write
     * lock, so the next change reads folders only once this one is
     * committed. Without the row (a database restored by hand), it is
     * written again.
     */
    public function lock(): void
    {
        $locks = $this->connection->table('locks');

        if ($this->connection->execute("UPDATE {$locks} SET version = version + 1 WHERE name = 'asset_folders'") === 0) {
            $this->connection->execute("INSERT INTO {$locks} (name, version) VALUES ('asset_folders', 1)");
        }
    }

    public function delete(string $id): void
    {
        $this->connection->execute('DELETE FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id]);
    }

    private function table(): string
    {
        return $this->connection->table('asset_folders');
    }
}
