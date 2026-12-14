<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Auth\Permission;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupVerifier;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;

/**
 * Base of the backup operations. A backup holds every record, person, and
 * file of the project, so they all need the project permission: admins
 * only.
 */
abstract readonly class BackupOperation implements Operation
{
    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * The backup, verification, or restore job `$id`; with `$lock`, locked until the
     * operation's transaction ends.
     *
     * @throws ResourceNotFound when there is none, or the job is of another kind
     */
    protected static function backupJob(JobRepository $jobs, string $id, bool $lock = false): Job
    {
        $job = $lock ? $jobs->lock($id) : $jobs->find($id);

        return $job !== null && in_array($job->kind, [BackupBuilder::KIND, BackupVerifier::KIND, BackupRestorer::KIND], true)
            ? $job
            : throw new ResourceNotFound(sprintf('Backup job "%s" does not exist.', $id));
    }
}
