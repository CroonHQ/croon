<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\Auth\Permission;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Update\ProInstaller;

/**
 * Base of the operations that install Croon Pro. Installing replaces code
 * every visitor runs, so they need the project permission: admins only.
 */
abstract readonly class ProOperation implements Operation
{
    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * The Pro install job `$id`; with `$lock`, locked until the operation's
     * transaction ends.
     *
     * @throws ResourceNotFound when there is none, or the job is of another kind
     */
    protected static function installJob(JobRepository $jobs, string $id, bool $lock = false): Job
    {
        $job = $lock ? $jobs->lock($id) : $jobs->find($id);

        return $job !== null && $job->kind === ProInstaller::KIND
            ? $job
            : throw new ResourceNotFound(sprintf('Pro install job "%s" does not exist.', $id));
    }
}
