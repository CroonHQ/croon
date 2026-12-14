<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Auth\ActorType;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupVerifier;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Runs one batch of a backup, a verification, or a restore (`id`) and
 * returns the job,
 * as `jobs.run` does for schema jobs: clients call it again while the job
 * runs and has no `error`, and closing the panel pauses it. Batches are
 * short (`SECONDS`): on SQLite the job's lock holds the database's write
 * lock, and editors saving meanwhile wait for it. Only the batch that ends
 * the job is logged. The one of a restore that exchanges the installation
 * for the backup runs before this operation's transaction, whose database it
 * replaces, and is logged in the restored one; only people run a restore.
 */
final readonly class RunBackup extends BackupOperation implements LogsItself, PreparesAhead
{
    public const float SECONDS = BackupBuilder::BATCH_SECONDS;

    public function __construct(
        private JobRepository $jobs,
        private BackupBuilder $builder,
        private BackupVerifier $verifier,
        private BackupRestorer $restorer,
        private OperationLog $log,
    ) {}

    public function name(): string
    {
        return 'backups.run';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Runs one batch of a backup, a verification, or a restore and returns the `job`. Call it again while the job runs and has no `error`.',
            Shape::object([
                'id' => Shape::uuid('ID of the backup, verification, or restore job.'),
            ]),
        );
    }

    public function parse(array $input): BackupJobInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new BackupJobInput((string) $id);
    }

    public function prepare(object $input, OperationContext $context): RunBackupInput
    {
        assert($input instanceof BackupJobInput);
        $startedAt = hrtime(true);
        $job = self::backupJob($this->jobs, $input->id);

        // Agents run other backups, so the operation is not `ForPeople`.
        if ($job->kind === BackupRestorer::KIND && $context->actor->type !== ActorType::User) {
            throw new OperationDenied('users_only');
        }

        return new RunBackupInput($input->id, $startedAt, BackupRestorer::isReadyToSwap($job), BackupRestorer::isReadyToSwap($job) ? $this->restorer->swap($input->id) : null);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RunBackupInput);
        $startedAt = $input->startedAt;

        // The restored database, which is the one open now, never had this job.
        if ($input->swapped?->state === JobState::Done) {
            return ['job' => $this->ended($input->swapped, $startedAt, $context)->toArray()];
        }

        $job = self::backupJob($this->jobs, $input->id, lock: true);

        if ($input->swapping) {
            return ['job' => ($input->swapped === null ? $job : $this->ended($this->jobs->save($input->swapped), $startedAt, $context))->toArray()];
        }

        if (! $job->state->runs()) {
            return ['job' => $job->toArray()];
        }

        $limits = new BatchLimits(seconds: self::SECONDS);
        $ran = match ($job->kind) {
            BackupBuilder::KIND => $this->builder->run($job, $limits),
            BackupRestorer::KIND => $this->restorer->run($job, $limits),
            default => $this->verifier->run($job, $limits),
        };

        return ['job' => $this->ended($this->jobs->save($ran), $startedAt, $context)->toArray()];
    }

    /**
     * The job, logged when the batch ended it.
     */
    private function ended(Job $ran, int|float $startedAt, OperationContext $context): Job
    {
        if ($ran->state === JobState::Done || $ran->state === JobState::Failed) {
            $outcome = $ran->state === JobState::Done ? Outcome::Succeeded : Outcome::Failed;
            $this->log->record($this->name(), $context->actor, $outcome, ['id' => $ran->id, 'kind' => $ran->kind, ...($ran->kind === BackupRestorer::KIND ? $ran->input : [])], intdiv((int) (hrtime(true) - $startedAt), 1_000_000), $context->now, $ran->error);
        }

        return $ran;
    }
}
