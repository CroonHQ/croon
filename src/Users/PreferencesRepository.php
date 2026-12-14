<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use JsonException;

/**
 * Stores each person's preferences as one JSON document, so a new
 * preference needs no new column.
 */
final readonly class PreferencesRepository
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * The person's preferences, or the defaults before they chose any.
     */
    public function find(string $userId): Preferences
    {
        $stored = $this->connection->fetchValue(
            'SELECT preferences FROM ' . $this->connection->table('user_preferences') . ' WHERE user_id = :id',
            ['id' => $userId],
        );

        try {
            return Preferences::fromStored(is_string($stored) ? json_decode($stored, true, 16, JSON_THROW_ON_ERROR) : null);
        } catch (JsonException) {
            return new Preferences();
        }
    }

    public function save(string $userId, Preferences $preferences): void
    {
        $table = $this->connection->table('user_preferences');
        $parameters = [
            'id' => $userId,
            'preferences' => json_encode($preferences->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'now' => Timestamp::format($this->clock->now()),
        ];
        $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE user_id = :id", ['id' => $userId]);

        $this->connection->execute(
            (int) (is_numeric($exists) ? $exists : 0) > 0
                ? "UPDATE {$table} SET preferences = :preferences, updated_at = :now WHERE user_id = :id"
                : "INSERT INTO {$table} (user_id, preferences, updated_at) VALUES (:id, :preferences, :now)",
            $parameters,
        );
    }
}
