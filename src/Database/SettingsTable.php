<?php

declare(strict_types=1);

namespace Croon\Database;

use Croon\Support\Clock;
use Croon\Support\Timestamp;
use JsonException;

/**
 * The `settings` table: one JSON value per named setting, with who changed
 * it last and when. The repositories of each kind of setting (the
 * project's, email) read and write their rows through it, so the table is
 * written one way only.
 */
final readonly class SettingsTable
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * The decoded values of the settings named, by name; a setting never
     * written, or whose value cannot be read, is missing.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public function read(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];

        foreach ($names as $index => $name) {
            $placeholders[] = ":name{$index}";
            $parameters["name{$index}"] = $name;
        }

        $rows = $this->connection->fetchAll(
            'SELECT name, value FROM ' . $this->connection->table('settings') . ' WHERE name IN (' . implode(', ', $placeholders) . ')',
            $parameters,
        );
        $values = [];

        foreach ($rows as $row) {
            if (! is_string($row['name']) || ! is_string($row['value'])) {
                continue;
            }

            try {
                $values[$row['name']] = json_decode($row['value'], true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // An unreadable value is as if it were never written.
            }
        }

        return $values;
    }

    /**
     * Stores a setting's value, recording who changed it.
     */
    public function write(string $name, mixed $value, string $actorId): void
    {
        $table = $this->connection->table('settings');
        $parameters = [
            'name' => $name,
            'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'actor' => $actorId,
            'now' => Timestamp::format($this->clock->now()),
        ];
        $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE name = :name", ['name' => $name]);

        $this->connection->execute(
            (int) (is_numeric($exists) ? $exists : 0) > 0
                ? "UPDATE {$table} SET value = :value, updated_by = :actor, updated_at = :now WHERE name = :name"
                : "INSERT INTO {$table} (name, value, updated_by, updated_at) VALUES (:name, :value, :actor, :now)",
            $parameters,
        );
    }

    /**
     * Stores the value `$from` of a setting again in another form, such as
     * a secret encrypted anew, leaving who changed it last and when as they
     * are. A setting changed since `$from` was read keeps its new value:
     * false then.
     */
    public function rewrite(string $name, mixed $from, mixed $to): bool
    {
        $encode = static fn(mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->connection->execute(
            'UPDATE ' . $this->connection->table('settings') . ' SET value = :to WHERE name = :name AND value = :from',
            ['name' => $name, 'from' => $encode($from), 'to' => $encode($to)],
        ) > 0;
    }

    /**
     * Removes a setting, so it reads as never written.
     */
    public function delete(string $name): void
    {
        $this->connection->execute('DELETE FROM ' . $this->connection->table('settings') . ' WHERE name = :name', ['name' => $name]);
    }
}
