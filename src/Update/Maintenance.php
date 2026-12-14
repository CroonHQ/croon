<?php

declare(strict_types=1);

namespace Croon\Update;

use DateTimeImmutable;
use JsonException;

/**
 * Maintenance mode, while an update replaces the code and migrates the
 * database, or a restored backup replaces the content: a flag file in
 * `storage/` (`maintenance.json`) with why it is on and when it lapses.
 * While it is on, the Content API, media, and every admin operation but the
 * updater's answer 503 with `Retry-After` (`holds()`), so nobody reads or
 * writes through half-replaced code. While a restore backs up what it will
 * replace (`RESTORING`), only what could write is held back: sites still
 * read. Agents reach the same operations as tools of one address, so the MCP
 * server runs and holds back every tool but those (`runs()`).
 *
 * A flag left by an update that stopped lapses after `MAX_SECONDS`, so a
 * site is not kept down by an abandoned update, except while the code may
 * be mixed: while a swap's journal says `swapping` (`$journal`), or after
 * a swap that could not be undone (`ROLLBACK_FAILED`), it stays on until
 * the files are restored and the flag is deleted by FTP
 * (https://croon.dev/docs/updates-and-backups › Rollback). One left by a
 * restore that stopped while exchanging the content (`RESTORE`, with its
 * journal there) stays until the next request undoes or finishes it.
 */
final readonly class Maintenance
{
    public const int MAX_SECONDS = 900;

    /** What clients are told to wait before trying again. */
    public const int RETRY_AFTER = 30;

    /** The reason of a flag that never lapses: the code may be mixed. */
    public const string ROLLBACK_FAILED = 'rollback_failed';

    /** A restore is backing up what it will replace. */
    public const string RESTORING = 'restoring';

    /** A restore is replacing the files and the database. */
    public const string RESTORE = 'restore';

    /**
     * Requests that still run: those the panel needs to sign in and follow
     * the update (health, sign-in, the project's name and logo, the panel's
     * shell, `me.get`, and the `updates.*` operations), and the MCP server,
     * which only runs those operations meanwhile.
     */
    private const string ALLOWED = '#^/(?:api/health|api/auth/(?:login|logout)|api/project(?:/logo/[^/]+)?|api/admin/(?:me\.get|updates\.[a-zA-Z]+)|api/mcp|admin(?:/.*)?)$#D';

    /** Requests that only follow, run, and stop a restore. */
    private const string RESTORES = '#^/api/admin/backups\.(?:list|run|cancel)$#D';

    /** Requests that only read what sites show. */
    private const string READS = '#^/(?:api/(?:content|sync)(?:/.*)?|media/.*)$#D';

    /**
     * @param  string|null  $journal  the swap journal (`CodeSwap`), read only once the flag lapsed
     * @param  string|null  $restoreJournal  the one of a restore (`BackupRestorer`), there only while it exchanges the content
     */
    public function __construct(
        private string $file,
        private ?string $journal = null,
        private ?string $restoreJournal = null,
    ) {}

    /**
     * Whether a request for `$pathInfo` waits while maintenance mode is on
     * for `$reason`.
     */
    public static function holds(string $pathInfo, string $reason): bool
    {
        $restores = in_array($reason, [self::RESTORING, self::RESTORE], true);

        return ! self::allows($pathInfo)
            && ! ($restores && preg_match(self::RESTORES, $pathInfo) === 1)
            && ! ($reason === self::RESTORING && preg_match(self::READS, $pathInfo) === 1);
    }

    /**
     * Whether a request for `$pathInfo` (relative to the installation's
     * URL) runs while maintenance mode is on, whatever the reason.
     */
    public static function allows(string $pathInfo): bool
    {
        return preg_match(self::ALLOWED, $pathInfo) === 1;
    }

    /**
     * Whether an operation runs while maintenance mode is on: the ones the
     * admin API still answers (`allows()`).
     */
    public static function runs(string $operation): bool
    {
        return self::allows('/api/admin/' . $operation);
    }

    /**
     * What a request held back is told, for the reason maintenance mode is on.
     */
    public static function detail(string $reason): string
    {
        return match ($reason) {
            self::ROLLBACK_FAILED => 'An update failed and could not be undone. The administrator must restore the files kept in storage/update/rollback/ by FTP.',
            self::RESTORING, self::RESTORE => 'A backup is being restored. Try again in a few minutes.',
            default => 'Croon is being updated. Try again in a minute.',
        };
    }

    public function isOn(DateTimeImmutable $now): bool
    {
        $flag = $this->read();

        if ($flag === null) {
            return false;
        }

        return $flag['until'] > $now->getTimestamp() || $flag['reason'] === self::ROLLBACK_FAILED
            || ($flag['reason'] === self::RESTORE && $this->restoreJournal !== null && is_file($this->restoreJournal))
            || $this->swapping();
    }

    /**
     * Why maintenance mode is on (`update`, `ROLLBACK_FAILED`, `RESTORING`,
     * or `RESTORE`), or null when it is off.
     */
    public function reason(DateTimeImmutable $now): ?string
    {
        return $this->isOn($now) ? ($this->read()['reason'] ?? null) : null;
    }

    /**
     * Turns it off if it was turned on for one of `$reasons`, also when it
     * lapsed already.
     */
    public function leaveFor(string ...$reasons): void
    {
        if (in_array($this->read()['reason'] ?? null, $reasons, true)) {
            $this->leave();
        }
    }

    /**
     * @throws UpdateFailed `write_failed`
     */
    public function enter(DateTimeImmutable $now, string $reason): void
    {
        $json = json_encode(['reason' => $reason, 'since' => $now->getTimestamp(), 'until' => $now->getTimestamp() + self::MAX_SECONDS], JSON_THROW_ON_ERROR);

        if (@file_put_contents($this->file, $json . "\n", LOCK_EX) === false) {
            throw new UpdateFailed('write_failed', 'Could not turn maintenance mode on.');
        }
    }

    public function leave(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * @return array{reason: string, until: int}|null
     */
    private function read(): ?array
    {
        if (! is_file($this->file)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($this->file), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // A flag being written counts as on, for as long as a valid one would.
            return ['reason' => 'update', 'until' => (int) filemtime($this->file) + self::MAX_SECONDS];
        }

        return [
            'reason' => is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : 'update',
            'until' => is_array($data) && is_int($data['until'] ?? null) ? $data['until'] : 0,
        ];
    }

    private function swapping(): bool
    {
        if ($this->journal === null || ! is_file($this->journal)) {
            return false;
        }

        try {
            $data = json_decode((string) file_get_contents($this->journal), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return true;
        }

        return is_array($data) && ($data['state'] ?? null) === 'swapping';
    }
}
