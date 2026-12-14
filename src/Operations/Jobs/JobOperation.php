<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Auth\Permission;
use Croon\Jobs\Job;
use Croon\Jobs\JobHandlers;
use Croon\Jobs\JobRepository;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Base of the operations on one job (`id`). Jobs rewrite content to follow
 * the structure, so they all need the schema permission; jobs of kinds
 * no handler of `$handlers` runs (backups) are not theirs, and read as
 * missing.
 */
abstract readonly class JobOperation implements Operation
{
    public function __construct(
        protected JobRepository $jobs,
        protected JobHandlers $handlers,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    /**
     * @throws ValidationFailed
     */
    public function parse(array $input): JobIdInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new JobIdInput((string) $id);
    }

    /**
     * The job named by the input; with `$lock`, locked until the operation's
     * transaction ends, for operations that change it.
     *
     * @throws ResourceNotFound
     */
    protected function job(object $input, bool $lock = false): Job
    {
        assert($input instanceof JobIdInput);
        $job = $lock ? $this->jobs->lock($input->id) : $this->jobs->find($input->id);

        return $job !== null && $this->handlers->handles($job->kind)
            ? $job
            : throw new ResourceNotFound(sprintf('Job "%s" does not exist.', $input->id));
    }
}
