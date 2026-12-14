<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use DateInterval;
use DateTimeImmutable;
use PDOException;

/**
 * Slows down password guessing: after five failed sign-ins for the same
 * email from the same address, or five wrong current passwords of one
 * signed-in person, further attempts wait out a 15-minute window. It also
 * limits requests for password reset emails, counting every request, by
 * email (three) and by client address (ten), under keys of their own, so
 * nobody floods a person's inbox or sends email in bulk through it.
 * Starting a count also removes the counts older than any window the table
 * is used for, so failures from new addresses do not accumulate.
 */
final readonly class LoginThrottle
{
    public const int MAXIMUM_FAILURES = 5;

    public const string WINDOW = 'PT15M';

    public const int MAXIMUM_RESETS_PER_EMAIL = 3;

    public const int MAXIMUM_RESETS_PER_ADDRESS = 10;

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public static function key(string $email, string $clientAddress): string
    {
        return hash('sha256', mb_strtolower(trim($email)) . '|' . $clientAddress);
    }

    /**
     * The key of a person's own password checks, such as changing their
     * password: one person, from any address.
     */
    public static function accountKey(string $userId): string
    {
        return hash('sha256', 'account|' . $userId);
    }

    /**
     * The key of password reset requests for one email, from any address.
     */
    public static function resetEmailKey(string $email): string
    {
        return hash('sha256', 'reset-email|' . mb_strtolower(trim($email)));
    }

    /**
     * The key of password reset requests from one client address, for any email.
     */
    public static function resetAddressKey(string $clientAddress): string
    {
        return hash('sha256', 'reset-address|' . $clientAddress);
    }

    /**
     * Seconds to wait before the next attempt, or 0 when attempts are
     * allowed: fewer than `$maximum` were counted in the window.
     */
    public function retryAfter(string $key, int $maximum = self::MAXIMUM_FAILURES): int
    {
        $row = $this->row($key);

        if ($row === null || $row['failures'] < $maximum) {
            return 0;
        }

        return max(0, $row['windowEnd']->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * Counts an attempt: a failed one, or any password reset request.
     */
    public function recordFailure(string $key): void
    {
        $row = $this->row($key);
        $now = Timestamp::format($this->clock->now());

        if ($row === null || $row['windowEnd'] <= $this->clock->now()) {
            $this->clear($key);
            $this->purgeExpired();

            try {
                $this->connection->execute(
                    'INSERT INTO ' . $this->connection->table('login_attempts')
                    . ' (key_hash, failures, first_failed_at) VALUES (:key, 1, :now)',
                    ['key' => $key, 'now' => $now],
                );

                return;
            } catch (PDOException) {
                // A concurrent failure inserted the row first: count this one too.
            }
        }

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('login_attempts') . ' SET failures = failures + 1 WHERE key_hash = :key',
            ['key' => $key],
        );
    }

    public function clear(string $key): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('login_attempts') . ' WHERE key_hash = :key',
            ['key' => $key],
        );
    }

    /**
     * Removes every count older than the longest window the table is used
     * for (`WindowThrottle`'s, a day). It runs only when a failure starts
     * a count, so it costs nothing on the other requests.
     */
    private function purgeExpired(): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('login_attempts') . ' WHERE first_failed_at < :expired',
            ['expired' => Timestamp::format($this->clock->now()->modify('-' . WindowThrottle::MAXIMUM_WINDOW . ' seconds'))],
        );
    }

    /**
     * @return array{failures: int, windowEnd: DateTimeImmutable}|null
     */
    private function row(string $key): ?array
    {
        $row = $this->connection->fetchAll(
            'SELECT failures, first_failed_at FROM ' . $this->connection->table('login_attempts') . ' WHERE key_hash = :key',
            ['key' => $key],
        )[0] ?? null;

        if (! is_numeric($row['failures'] ?? null) || ! is_string($row['first_failed_at'] ?? null)) {
            return null;
        }

        return [
            'failures' => (int) $row['failures'],
            'windowEnd' => Timestamp::parse($row['first_failed_at'])->add(new DateInterval(self::WINDOW)),
        ];
    }
}
