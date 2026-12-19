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
 * signed-in person, further attempts wait out a 15-minute window, and so
 * do sign-ins for one email after twenty from any address, which is what
 * slows guessing spread over many addresses. A sign-in
 * is counted before its password is checked, so attempts sent at once
 * cannot all pass, and an IPv6 address counts as its /64 network, which is
 * what one connection is given. It also
 * limits requests for password reset emails, counting every request, by
 * email (three) and by client address (ten), under keys of their own, so
 * nobody floods a person's inbox or sends email in bulk through it.
 * The first count of a key also removes the counts older than any window
 * the table is used for, so failures from new addresses do not accumulate.
 */
final readonly class LoginThrottle
{
    public const int MAXIMUM_FAILURES = 5;

    /** Failed sign-ins for one email, from any address, before the wait. */
    public const int MAXIMUM_FAILURES_PER_EMAIL = 20;

    public const string WINDOW = 'PT15M';

    public const int MAXIMUM_RESETS_PER_EMAIL = 3;

    public const int MAXIMUM_RESETS_PER_ADDRESS = 10;

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public static function key(string $email, string $clientAddress): string
    {
        return hash('sha256', mb_strtolower(trim($email)) . '|' . self::network($clientAddress));
    }

    /**
     * The key of sign-ins for one email, from any address.
     */
    public static function emailKey(string $email): string
    {
        return hash('sha256', 'sign-in-email|' . mb_strtolower(trim($email)));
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
        return hash('sha256', 'reset-address|' . self::network($clientAddress));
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
     * Counts a sign-in attempt before its password is checked, and answers
     * the seconds to wait when it is one too many, or 0 when it may go on.
     * Whoever signs in then clears the count.
     */
    public function attempt(string $key, int $maximum = self::MAXIMUM_FAILURES): int
    {
        $this->recordFailure($key);
        $row = $this->row($key);

        if ($row === null || $row['failures'] <= $maximum) {
            return 0;
        }

        return max(0, $row['windowEnd']->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * Counts a sign-in for `$email` from `$clientAddress` before its
     * password is checked, under both of its limits, and answers the
     * seconds to wait when it is past either, or 0 when it may go on.
     */
    public function signIn(string $email, string $clientAddress): int
    {
        return max(
            $this->attempt(self::key($email, $clientAddress)),
            $this->attempt(self::emailKey($email), self::MAXIMUM_FAILURES_PER_EMAIL),
        );
    }

    /**
     * Forgets the failed sign-ins for `$email`, whose password was right:
     * those from `$clientAddress` and those from any address.
     */
    public function signedIn(string $email, string $clientAddress): void
    {
        $this->clear(self::key($email, $clientAddress));
        $this->clear(self::emailKey($email));
    }

    /**
     * Counts an attempt: a failed one, or any password reset request.
     */
    public function recordFailure(string $key): void
    {
        $table = $this->connection->table('login_attempts');
        $now = $this->clock->now();

        // Each step is one statement, and none deletes a count that is running:
        // attempts made at the same moment are all counted, whichever comes first.
        $restarted = $this->connection->execute(
            "UPDATE {$table} SET failures = 1, first_failed_at = :now WHERE key_hash = :key AND first_failed_at <= :expired",
            ['key' => $key, 'now' => Timestamp::format($now), 'expired' => Timestamp::format($now->sub(new DateInterval(self::WINDOW)))],
        ) === 1;

        if ($restarted || $this->increment($key)) {
            return;
        }

        $this->purgeExpired();

        try {
            $this->connection->execute(
                "INSERT INTO {$table} (key_hash, failures, first_failed_at) VALUES (:key, 1, :now)",
                ['key' => $key, 'now' => Timestamp::format($now)],
            );
        } catch (PDOException) {
            // A concurrent attempt inserted the row first: count this one too.
            $this->increment($key);
        }
    }

    public function clear(string $key): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('login_attempts') . ' WHERE key_hash = :key',
            ['key' => $key],
        );
    }

    /**
     * Adds one to the count of `$key`, and says whether there was one.
     */
    private function increment(string $key): bool
    {
        return $this->connection->execute(
            'UPDATE ' . $this->connection->table('login_attempts') . ' SET failures = failures + 1 WHERE key_hash = :key',
            ['key' => $key],
        ) === 1;
    }

    /**
     * The network attempts from an address are counted under: the /64 of
     * an IPv6 address, which is what one connection is given, and the
     * address itself otherwise (IPv4, also when mapped into IPv6 as
     * `::ffff:203.0.113.7`).
     */
    public static function network(string $address): string
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($address);

        if ($packed === false || str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return $address;
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Removes every count older than the longest window the table is used
     * for (`WindowThrottle`'s, a day). It runs only with the first count
     * of a key, so it costs nothing on the other requests.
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
