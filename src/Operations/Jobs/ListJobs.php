<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Auth\Permission;
use Croon\Jobs\Job;
use Croon\Jobs\JobHandlers;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Ids;
use Croon\Validation\ValidationFailed;

/**
 * Jobs that have not ended, oldest first, then the latest ended ones, of
 * one model (`modelId`) when given, so clients can resume what was left
 * running. Only kinds `jobs.*` runs: backups are listed by `backups.list`.
 */
final readonly class ListJobs implements Operation
{
    public const int RECENT = 20;

    public function __construct(
        private JobRepository $jobs,
        private JobHandlers $handlers,
    ) {}

    public function name(): string
    {
        return 'jobs.list';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the jobs that have not ended, oldest first, then the latest ended ones, to resume what was left running. Backups are listed by `backups.list`.',
            Shape::object([
                'modelId' => Shape::string('Lists only the jobs of this model, `m_` followed by 12 lowercase letters or digits.')->optional(),
            ]),
        );
    }

    public function parse(array $input): ListJobsInput
    {
        $modelId = $input['modelId'] ?? null;

        if ($modelId !== null && (! is_string($modelId) || preg_match(Ids::MODEL_PATTERN, $modelId) !== 1)) {
            throw new ValidationFailed(['modelId' => 'invalid']);
        }

        return new ListJobsInput($modelId);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ListJobsInput);
        $kinds = $this->handlers->kinds();
        $active = $this->jobs->inStates(JobState::active(), $kinds, $input->modelId);
        $ended = array_filter(
            $this->jobs->latest(self::RECENT, $input->modelId, $kinds),
            static fn(Job $job): bool => ! in_array($job->state, JobState::active(), true),
        );

        return ['jobs' => array_map(static fn(Job $job): array => JobView::of($job, $context->actor->access), [...$active, ...array_values($ended)])];
    }
}
