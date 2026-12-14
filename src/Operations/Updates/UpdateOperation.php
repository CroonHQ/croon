<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Auth\Permission;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Update\ReleaseInstaller;

/**
 * Base of the update operations. Installing a release replaces the code
 * every visitor runs, so they all need the project permission: admins
 * only.
 */
abstract readonly class UpdateOperation implements Operation
{
    /** What `acceptPro` means, for the operations that start an update. */
    protected const string ACCEPT_PRO = 'Whether the person accepts that the loaded Croon Pro is left unloaded, its fields locked and nothing lost, until the Pro release for the new major version is installed (`pro.install`).';

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * The update job `$id`; with `$lock`, locked until the operation's
     * transaction ends.
     *
     * @throws ResourceNotFound when there is none, or the job is of another kind
     */
    protected static function updateJob(JobRepository $jobs, string $id, bool $lock = false): Job
    {
        $job = $lock ? $jobs->lock($id) : $jobs->find($id);

        return $job !== null && $job->kind === ReleaseInstaller::KIND
            ? $job
            : throw new ResourceNotFound(sprintf('Update job "%s" does not exist.', $id));
    }
}
