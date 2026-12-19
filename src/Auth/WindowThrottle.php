<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Database\Connection;
use Croon\Extension\PublicThrottle;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use PDOException;

/**
 * The throttle of public endpoints: attempts counted by key in a window
 * that starts with the first one, in the table sign-ins are counted in
 * (`LoginThrottle`), under keys hashed with a prefix of their own, so a
 * package's keys never meet the core's. Each call names its window, of
 * at most `MAXIMUM_WINDOW`; once it has passed, the count starts again.
 * Starting a count removes every count older than that, sign-ins' too,
 * whose windows are shorter, so the table never grows with addresses.
 */
final readonly class WindowThrottle implements PublicThrottle
{
    /** The longest window a count is kept for: a day. */
    public const int MAXIMUM_WINDOW = 86_400;

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public function retryAfter(string $key, int $max, int $windowSeconds): ?int
    {
        $row = $this->row($key);

        if ($row === null) {
            return null;
        }

        $left = $row['first'] + min($windowSeconds, self::MAXIMUM_WINDOW) - $this->clock->now()->getTimestamp();

        if ($left <= 0) {
            $this->clear($key);

            return null;
        }

        return $row['count'] < $max ? null : $left;
    }

    /**
     * Counts an attempt under `$key` and answers the seconds to wait when
     * it is one more than `$max` in the window, or null when it may go on.
     * Counting comes first, in statements that never delete a running
     * count, so attempts made at the same moment cannot all pass.
     */
    public function attempt(string $key, int $max, int $windowSeconds): ?int
    {
        $now = $this->clock->now();
        $window = max(1, min($windowSeconds, self::MAXIMUM_WINDOW));
        $restarted = $this->connection->execute(
            'UPDATE ' . $this->connection->table('login_attempts')
            . ' SET failures = 1, first_failed_at = :now WHERE key_hash = :key AND first_failed_at <= :expired',
            ['key' => self::hash($key), 'now' => Timestamp::format($now), 'expired' => Timestamp::format($now->modify("-{$window} seconds"))],
        ) === 1;

        if (! $restarted) {
            $this->hit($key);
        }

        $row = $this->row($key);

        return $row === null || $row['count'] <= $max ? null : max(1, $row['first'] + $window - $now->getTimestamp());
    }

    public function hit(string $key): void
    {
        $table = $this->connection->table('login_attempts');

        if ($this->row($key) === null) {
            $this->connection->execute(
                "DELETE FROM {$table} WHERE first_failed_at < :expired",
                ['expired' => Timestamp::format($this->clock->now()->modify('-' . self::MAXIMUM_WINDOW . ' seconds'))],
            );

            try {
                $this->connection->execute(
                    "INSERT INTO {$table} (key_hash, failures, first_failed_at) VALUES (:key, 1, :now)",
                    ['key' => self::hash($key), 'now' => Timestamp::format($this->clock->now())],
                );

                return;
            } catch (PDOException) {
                // A concurrent attempt inserted the row first: count this one too.
            }
        }

        $this->connection->execute("UPDATE {$table} SET failures = failures + 1 WHERE key_hash = :key", ['key' => self::hash($key)]);
    }

    private function clear(string $key): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('login_attempts') . ' WHERE key_hash = :key',
            ['key' => self::hash($key)],
        );
    }

    /**
     * @return array{count: int, first: int}|null
     */
    private function row(string $key): ?array
    {
        $row = $this->connection->fetchAll(
            'SELECT failures, first_failed_at FROM ' . $this->connection->table('login_attempts') . ' WHERE key_hash = :key',
            ['key' => self::hash($key)],
        )[0] ?? null;

        if (! is_numeric($row['failures'] ?? null) || ! is_string($row['first_failed_at'] ?? null)) {
            return null;
        }

        return ['count' => (int) $row['failures'], 'first' => Timestamp::parse($row['first_failed_at'])->getTimestamp()];
    }

    private static function hash(string $key): string
    {
        return hash('sha256', 'public|' . $key);
    }
}
