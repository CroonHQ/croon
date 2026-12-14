<?php

declare(strict_types=1);

namespace Acme\Icons;

use Croon\Database\Connection;

/**
 * The icons of the set, as the extension's table holds them.
 *
 * @phpstan-type Icon array{name: string, label: string, svg: string, updatedAt: string}
 */
final readonly class Icons
{
    public const string TABLE = 'icons_icons';

    /** An icon's name: up to 40 lowercase letters, digits, and hyphens, as sites refer to it. */
    public const string NAME = '/^(?=.{1,40}$)[a-z0-9]+(-[a-z0-9]+)*$/D';

    public const int NAME_LENGTH = 40;

    public const int LABEL_LENGTH = 80;

    public function __construct(private Connection $connection) {}

    /**
     * Every icon, by name.
     *
     * @return list<Icon>
     */
    public function all(): array
    {
        return array_map(self::icon(...), $this->connection->fetchAll(
            'SELECT name, label, svg, updated_at FROM ' . $this->connection->table(self::TABLE) . ' ORDER BY name',
        ));
    }

    /**
     * @return Icon|null
     */
    public function find(string $name): ?array
    {
        $rows = $this->connection->fetchAll(
            'SELECT name, label, svg, updated_at FROM ' . $this->connection->table(self::TABLE) . ' WHERE name = :name',
            ['name' => $name],
        );

        return $rows === [] ? null : self::icon($rows[0]);
    }

    /**
     * Adds the icon, or replaces the one with its name.
     *
     * @param  Icon  $icon
     */
    public function save(array $icon): void
    {
        $table = $this->connection->table(self::TABLE);
        $values = ['name' => $icon['name'], 'label' => $icon['label'], 'svg' => $icon['svg'], 'updated' => $icon['updatedAt']];

        if ($this->find($icon['name']) === null) {
            $this->connection->execute("INSERT INTO {$table} (name, label, svg, updated_at) VALUES (:name, :label, :svg, :updated)", $values);
        } else {
            $this->connection->execute("UPDATE {$table} SET label = :label, svg = :svg, updated_at = :updated WHERE name = :name", $values);
        }
    }

    public function delete(string $name): bool
    {
        return $this->connection->execute(
            'DELETE FROM ' . $this->connection->table(self::TABLE) . ' WHERE name = :name',
            ['name' => $name],
        ) > 0;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return Icon
     */
    private static function icon(array $row): array
    {
        return [
            'name' => self::text($row['name'] ?? null),
            'label' => self::text($row['label'] ?? null),
            'svg' => self::text($row['svg'] ?? null),
            'updatedAt' => self::text($row['updated_at'] ?? null),
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
