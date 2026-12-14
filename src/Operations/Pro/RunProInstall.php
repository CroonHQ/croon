<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Operations\Shape;
use Croon\Operations\Updates\UpdateJobInput;
use Croon\Update\ProInstaller;

/**
 * Runs one batch of a Pro install (`id`) and returns the job: clients
 * call it again while the job runs and has no `error`. Only the batch
 * that ends the job is logged.
 */
final readonly class RunProInstall extends ProOperation implements LogsItself
{
    public function __construct(
        private JobRepository $jobs,
        private ProInstaller $installer,
        private OperationLog $log,
    ) {}

    public function name(): string
    {
        return 'pro.run';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Runs one batch of a Croon Pro install and returns the job; call it again while the job runs and has no `error`.',
            Shape::object([
                'id' => Shape::uuid('ID of the install job, from `pro.install` or `pro.status`.'),
            ]),
        );
    }

    public function parse(array $input): UpdateJobInput
    {
        return UpdateJobInput::parse($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateJobInput);
        $startedAt = hrtime(true);
        $job = self::installJob($this->jobs, $input->id, lock: true);

        if (! $job->state->runs()) {
            return ['job' => $job->toArray()];
        }

        $ran = $this->jobs->save($this->installer->run($job, new BatchLimits()));

        if (in_array($ran->state, [JobState::Done, JobState::Failed], true)) {
            $outcome = $ran->state === JobState::Failed ? Outcome::Failed : Outcome::Succeeded;
            $this->log->record($this->name(), $context->actor, $outcome, ['id' => $ran->id, 'version' => $ran->input['version'] ?? null], intdiv(hrtime(true) - $startedAt, 1_000_000), $context->now, $ran->error);
        }

        return ['job' => $ran->toArray()];
    }
}
