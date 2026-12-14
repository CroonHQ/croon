<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

use Closure;
use Croon\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Starts the scheduler without cron. After requests, `whenDue()` checks at
 * most once a minute: it reads when it last checked from a small file in
 * `storage/`, so most requests only read that file, and a lock on it keeps
 * two requests from checking at once. The scheduler's own address and a
 * host's cron call `now()`, which checks whenever the lock is free. A
 * check is one indexed lookup for a due schedule; the runner is only built
 * when there is one. Each check then runs packages' housekeeping
 * (`Croon\Extension\Housekeeping`), even when the schedules failed.
 */
final readonly class ScheduleTrigger
{
    /** Seconds between runs started by requests. */
    public const int INTERVAL_SECONDS = 60;

    /**
     * @param  string  $file  where the time of the last run is kept, and the lock taken
     * @param  Closure(): ScheduleRunner  $runner
     * @param  Closure(): void  $housekeeping  runs packages' housekeeping, each failure caught
     */
    public function __construct(
        private string $file,
        private Clock $clock,
        private ScheduleRepository $schedules,
        private Closure $runner,
        private Closure $housekeeping,
    ) {}

    /**
     * Checks for due schedules, and runs them, when a minute has passed
     * since the last check and no other request is checking; null when it
     * did not check.
     */
    public function whenDue(): ?ScheduleReport
    {
        if (! $this->due()) {
            return null;
        }

        return $this->locked(fn(): ?ScheduleReport => $this->due() ? $this->start() : null);
    }

    /**
     * Checks for due schedules now, and runs them, unless another request
     * is checking (null).
     */
    public function now(): ?ScheduleReport
    {
        return $this->locked($this->start(...));
    }

    /**
     * When the scheduler last checked, or null before it ever did; another
     * request may have just changed it.
     *
     * @phpstan-impure
     */
    public function lastRun(): ?DateTimeImmutable
    {
        $contents = is_file($this->file) ? file_get_contents($this->file) : false;

        if ($contents === false || preg_match('/^\d+$/D', trim($contents)) !== 1) {
            return null;
        }

        return (new DateTimeImmutable('@' . trim($contents)))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @phpstan-impure
     */
    private function due(): bool
    {
        $last = $this->lastRun();

        return $last === null || $this->clock->now()->getTimestamp() - $last->getTimestamp() >= self::INTERVAL_SECONDS;
    }

    private function start(): ScheduleReport
    {
        file_put_contents($this->file, (string) $this->clock->now()->getTimestamp());
        try {
            return $this->schedules->hasDue($this->clock->now()) ? ($this->runner)()->run() : new ScheduleReport();
        } finally {
            ($this->housekeeping)();
        }
    }

    /**
     * Runs `$callback` holding the lock, or answers null at once while
     * another request holds it.
     *
     * @param  callable(): ?ScheduleReport  $callback
     */
    private function locked(callable $callback): ?ScheduleReport
    {
        $lock = @fopen($this->file . '.lock', 'c');

        if ($lock === false) {
            return null;
        }

        try {
            return flock($lock, LOCK_EX | LOCK_NB) ? $callback() : null;
        } finally {
            fclose($lock);
        }
    }
}
