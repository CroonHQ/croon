<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use JsonException;

/**
 * Records the schema the database was last brought in line with: its hash,
 * so Croon can tell when the files changed outside the panel (a
 * deployment, a pull) and changes are pending, and a snapshot of its files,
 * so it can tell what changed (see `PendingChanges`). Both are written
 * together, in the transaction of the change that applies them.
 */
final readonly class SchemaState
{
    private const string APPLIED_HASH = 'applied_hash';

    private const string APPLIED_SNAPSHOT = 'applied';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public function appliedHash(): ?string
    {
        $value = $this->connection->fetchValue(
            'SELECT value FROM ' . $this->connection->table('schema_state') . ' WHERE name = :name',
            ['name' => self::APPLIED_HASH],
        );

        return is_string($value) ? $value : null;
    }

    /**
     * Whether the database reflects `$schema`: its hash is the applied one,
     * or, on a fresh installation that applied nothing, it has no models.
     */
    public function inSync(Schema $schema): bool
    {
        $applied = $this->appliedHash();

        return $applied === null ? $schema->models() === [] : $applied === $schema->hash();
    }

    /**
     * The files of the applied schema by path, as `SchemaFiles::filesOf()`
     * wrote them; null when none was kept (an installation from before
     * snapshots, or one that never applied a schema), and when the one
     * kept is not of the applied hash (a database restored from a dump
     * older than its hash, for example): a stale snapshot is no snapshot.
     *
     * @return array<string, string>|null
     */
    public function appliedFiles(): ?array
    {
        $rows = $this->connection->fetchAll(
            'SELECT hash, files FROM ' . $this->connection->table('schema_snapshot') . ' WHERE name = :name',
            ['name' => self::APPLIED_SNAPSHOT],
        );
        $value = $rows[0]['files'] ?? null;
        $applied = $this->appliedHash();

        if (! is_string($value) || $applied === null || ($rows[0]['hash'] ?? null) !== $applied) {
            return null;
        }

        try {
            $files = json_decode($value, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($files)) {
            return null;
        }

        $texts = [];

        foreach ($files as $path => $text) {
            if (! is_string($text)) {
                return null;
            }

            $texts[(string) $path] = $text;
        }

        return $texts;
    }

    /**
     * Records `$schema` as applied: its hash and the snapshot of its files.
     */
    public function markApplied(Schema $schema): void
    {
        $hash = $schema->hash();
        $now = Timestamp::format($this->clock->now());
        $parameters = ['name' => self::APPLIED_HASH, 'value' => $hash, 'now' => $now];
        $updated = $this->connection->execute(
            'UPDATE ' . $this->connection->table('schema_state') . ' SET value = :value, updated_at = :now WHERE name = :name',
            $parameters,
        );

        if ($updated === 0 && $this->appliedHash() === null) {
            $this->connection->execute(
                'INSERT INTO ' . $this->connection->table('schema_state') . ' (name, value, updated_at) VALUES (:name, :value, :now)',
                $parameters,
            );
        }

        $table = $this->connection->table('schema_snapshot');
        $snapshot = ['name' => self::APPLIED_SNAPSHOT, 'hash' => $hash, 'files' => CanonicalJson::encode((object) SchemaFiles::filesOf($schema)), 'now' => $now];
        $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE name = :name", ['name' => self::APPLIED_SNAPSHOT]);

        $this->connection->execute(
            (int) (is_numeric($exists) ? $exists : 0) === 0
                ? "INSERT INTO {$table} (name, hash, files, applied_at) VALUES (:name, :hash, :files, :now)"
                : "UPDATE {$table} SET hash = :hash, files = :files, applied_at = :now WHERE name = :name",
            $snapshot,
        );
    }
}
