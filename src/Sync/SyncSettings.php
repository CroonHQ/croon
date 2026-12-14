<?php

declare(strict_types=1);

namespace Croon\Sync;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;

/**
 * How long the change log keeps changes (`sync.retentionDays` in the
 * `settings` table), which is how long a sync cursor stays usable. Admins
 * change it in Settings › Integrations › Sync API.
 */
final readonly class SyncSettings
{
    public const int DEFAULT_RETENTION_DAYS = 30;

    public const int MAX_RETENTION_DAYS = 365;

    private const string RETENTION = 'sync.retentionDays';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public function retentionDays(): int
    {
        $value = $this->connection->fetchValue(
            'SELECT value FROM ' . $this->connection->table('settings') . ' WHERE name = :name',
            ['name' => self::RETENTION],
        );
        $days = is_string($value) ? json_decode($value) : null;

        return is_int($days) && $days >= 1 && $days <= self::MAX_RETENTION_DAYS ? $days : self::DEFAULT_RETENTION_DAYS;
    }

    public function saveRetentionDays(int $days, string $actorId): void
    {
        $table = $this->connection->table('settings');
        $parameters = ['name' => self::RETENTION, 'value' => (string) $days, 'actor' => $actorId, 'now' => Timestamp::format($this->clock->now())];
        $updated = $this->connection->execute(
            "UPDATE {$table} SET value = :value, updated_by = :actor, updated_at = :now WHERE name = :name",
            $parameters,
        );

        if ($updated === 0) {
            $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE name = :name", ['name' => self::RETENTION]);

            if ((int) (is_numeric($exists) ? $exists : 0) === 0) {
                $this->connection->execute(
                    "INSERT INTO {$table} (name, value, updated_by, updated_at) VALUES (:name, :value, :actor, :now)",
                    $parameters,
                );
            }
        }
    }
}
