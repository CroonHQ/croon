<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

use Croon\Auth\Actor;
use Croon\Auth\Authenticator;
use Croon\Content\RecordRepository;
use Croon\Operations\Engine;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Support\Clock;
use Croon\Validation\ValidationFailed;
use DateInterval;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Carries out the schedules that are due, a few at a time within a time
 * budget, so a run fits any request on shared hosting. Each one runs
 * `records.publish` or `records.unpublish` through the operations engine,
 * as the scheduler acting for whoever planned it, with their access now:
 * the same checks, change log, webhooks, revisions, and operation log as
 * a publication by hand. The draft is published as it is when the time
 * comes. A refusal (what publishing still needs, a role that no longer
 * allows it or no longer reads the model, a planner who is no longer
 * active) marks the schedule failed and is logged; a record being
 * converted is tried again on a later run, and so is one an unexpected
 * error stopped, once: a second such error fails it.
 */
final readonly class ScheduleRunner
{
    /** Schedules carried out in one run at most. */
    public const int BATCH = 10;

    /** Seconds after which a run starts no other schedule. */
    public const int BUDGET_SECONDS = 5;

    /** How long a runner holds a schedule: one that dies lets it go then. */
    private const string LEASE = 'PT2M';

    /** Runs an unexpected error may stop before the schedule fails. */
    private const int MAX_ATTEMPTS = 2;

    public function __construct(
        private ScheduleRepository $schedules,
        private RecordRepository $records,
        private Engine $engine,
        private Authenticator $authenticator,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function run(int $limit = self::BATCH): ScheduleReport
    {
        $deadline = $this->clock->now()->getTimestamp() + self::BUDGET_SECONDS;
        $report = new ScheduleReport();

        foreach ($this->schedules->due($this->clock->now(), $limit) as $schedule) {
            $now = $this->clock->now();

            if ($now->getTimestamp() >= $deadline) {
                break;
            }

            if ($this->schedules->claim($schedule->id, $now, $now->add(new DateInterval(self::LEASE)))) {
                $report = $report->with($this->carryOut($schedule));
            }
        }

        return $report;
    }

    /**
     * Runs one claimed schedule and answers how it went: `done`, `failed`,
     * or `retry`.
     *
     * @return 'done'|'failed'|'retry'
     */
    private function carryOut(Schedule $schedule): string
    {
        $planner = $this->authenticator->planner($schedule->actorType, $schedule->actorId);

        if ($planner === null) {
            return $this->fail($schedule, 'planner_inactive');
        }

        try {
            $this->engine->run(Actor::scheduler($planner), $schedule->action->operation(), ['id' => $schedule->recordId]);

            return 'done';
        } catch (ValidationFailed $exception) {
            return $this->fail($schedule, 'invalid', $exception->errors);
        } catch (OperationDenied $exception) {
            return $this->fail($schedule, $exception->reason);
        } catch (ResourceNotFound) {
            // A record that still exists is of a model the planner no longer reads.
            if ($this->records->find($schedule->recordId) !== null) {
                return $this->fail($schedule, 'forbidden');
            }

            $this->schedules->cancel($schedule->recordId, $schedule->action);

            return 'done';
        } catch (OperationConflict) {
            // Its model is being converted, or another request changed the
            // record as it ran: a later run tries again.
            $this->schedules->release($schedule->id);

            return 'retry';
        } catch (Throwable $exception) {
            $this->logger->error($exception->getMessage(), ['exception' => $exception]);

            if ($schedule->attempts + 1 < self::MAX_ATTEMPTS) {
                $this->schedules->retryLater($schedule->id);

                return 'retry';
            }

            return $this->fail($schedule, 'failed');
        }
    }

    /**
     * @param  array<string, string>  $errors
     * @return 'failed'
     */
    private function fail(Schedule $schedule, string $reason, array $errors = []): string
    {
        $this->schedules->fail($schedule->id, $reason, $errors);
        $this->logger->warning(sprintf('Scheduled %s of record %s failed: %s.', $schedule->action->value, $schedule->recordId, $reason), ['errors' => $errors]);

        return 'failed';
    }
}
