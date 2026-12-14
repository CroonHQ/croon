<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\Backup;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;

/**
 * Deletes a finished backup (`file`) for good, refused while it is being
 * verified (`verifying`) or restored (`restoring`).
 */
final readonly class DeleteBackup extends BackupOperation implements Destructive
{
    public function __construct(
        private BackupStore $store,
        private JobRepository $jobs,
    ) {}

    public function name(): string
    {
        return 'backups.delete';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a finished backup for good. It is refused while the backup is being verified (`verifying`) or restored (`restoring`).',
            Shape::object([
                'file' => Shape::string('File name of the backup, as `backups.list` gives it.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof BackupFileInput);

        return sprintf('delete the backup “%s” for good', $this->backup($input->file)->file);
    }

    public function parse(array $input): BackupFileInput
    {
        return new BackupFileInput(VerifyBackup::file($input));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof BackupFileInput);

        $this->backup($input->file);

        foreach ($this->jobs->inStates(JobState::active(), BackupVerifier::KIND, BackupBuilder::SUBJECT, lock: true) as $job) {
            if (($job->input['file'] ?? null) === $input->file) {
                throw new OperationConflict('verifying');
            }
        }

        foreach ($this->jobs->inStates(JobState::active(), BackupRestorer::KIND, lock: true) as $job) {
            if (($job->input['file'] ?? null) === $input->file) {
                throw new OperationConflict('restoring');
            }
        }

        $this->store->delete($input->file);

        return ['deleted' => $input->file];
    }

    /**
     * @throws ResourceNotFound
     */
    private function backup(string $file): Backup
    {
        return $this->store->find($file) ?? throw new ResourceNotFound(sprintf('Backup "%s" does not exist.', $file));
    }
}
