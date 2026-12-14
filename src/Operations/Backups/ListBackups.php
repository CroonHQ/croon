<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\Backup;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Backups\ContentCounter;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettingsEditor;

/**
 * Finished backups, newest first; `job`, the backup, verification, or
 * restore that has not ended (null when none), so the panel resumes one left
 * running; `content`, how many models and records there are now, to compare
 * with a backup's;
 * `keep`, how many backups are kept; and `freeBytes`, the free space on
 * the disk that holds them, or null where the host does not tell.
 */
final readonly class ListBackups extends BackupOperation
{
    public function __construct(
        private BackupStore $store,
        private JobRepository $jobs,
        private ProjectSettingsEditor $settings,
        private ContentCounter $counter,
    ) {}

    public function name(): string
    {
        return 'backups.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists finished backups, newest first, with the unfinished backup, verification, or restore `job` (null when none), the models and records there are now (`content`), how many backups are kept (`keep`), and the `freeBytes` of disk left (null where unknown).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        // Exports share the subject, one at a time with backups, and are listed with packages.
        // A restore comes first: the backup it makes is part of it.
        $job = $this->jobs->inStates(JobState::active(), BackupRestorer::KIND)[0] ?? $this->jobs->inStates(JobState::active(), [BackupBuilder::KIND, BackupVerifier::KIND], BackupBuilder::SUBJECT)[0] ?? null;

        return [
            'backups' => array_map(static fn(Backup $backup): array => $backup->toArray(), $this->store->all()),
            'job' => $job?->toArray(),
            'content' => $this->counter->count()?->toArray(),
            'keep' => $this->settings->get()->keepBackups,
            'freeBytes' => $this->store->freeBytes(),
        ];
    }
}
