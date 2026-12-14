<?php

declare(strict_types=1);

namespace Croon\Operations\Scheduler;

use Croon\Auth\Permission;
use Croon\Content\Scheduling\ScheduleRepository;
use Croon\Content\Scheduling\SchedulerKey;
use Croon\Content\Scheduling\ScheduleTrigger;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * What admins need to make scheduled publishing punctual: the scheduler's
 * address with its key (`path`, from the installation's root), for a
 * host's cron or an uptime monitor; when it last ran (`lastRunAt`, by
 * either trigger, null before it ever did); and how many schedules are
 * past their time and not done (`overdue`), which a working cron keeps at
 * zero. Admins only: the address runs the scheduler for anyone who has it.
 */
final readonly class GetScheduler implements Operation
{
    public function __construct(
        private string $secret,
        private ScheduleTrigger $trigger,
        private ScheduleRepository $schedules,
    ) {}

    public function name(): string
    {
        return 'scheduler.get';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            "Returns what admins need to make scheduled publishing punctual: the scheduler's address with its key (`path`), when it last ran (`lastRunAt`), and how many schedules are overdue (`overdue`).",
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return [
            'path' => '/api/scheduler/' . SchedulerKey::of($this->secret),
            'lastRunAt' => $this->trigger->lastRun()?->format('Y-m-d\TH:i:s\Z'),
            'overdue' => $this->schedules->countDue($context->now),
        ];
    }
}
