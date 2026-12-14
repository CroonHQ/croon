<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ReleaseInstaller;

/**
 * Confirms an update whose release is downloaded, verified, and staged
 * (`checked`): the next `updates.run` replaces the code. Make a backup
 * first (Settings › Backups); the panel asks for it.
 */
final readonly class ConfirmUpdate extends UpdateOperation implements Destructive
{
    public function __construct(
        private JobRepository $jobs,
        private ReleaseInstaller $installer,
    ) {}

    public function name(): string
    {
        return 'updates.confirm';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Confirms an update whose release is downloaded, verified, and staged (`checked`), so the next `updates.run` replaces the code. Make a backup first.',
            Shape::object([
                'id' => Shape::uuid('ID of the update job, from `updates.start`, `updates.upload`, or `updates.status`.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof UpdateJobInput);
        $job = self::updateJob($this->jobs, $input->id);
        $from = $job->report['from'] ?? null;
        $to = $job->input['version'] ?? null;

        return is_string($from) && is_string($to)
            ? sprintf('update Croon from %s to %s, replacing its code', $from, $to)
            : 'update Croon to the staged release, replacing its code';
    }

    public function parse(array $input): UpdateJobInput
    {
        return UpdateJobInput::parse($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateJobInput);
        $job = self::updateJob($this->jobs, $input->id, lock: true);

        if ($job->state !== JobState::Checked) {
            throw new OperationConflict($job->state->isActive() ? 'not_ready' : 'finished');
        }

        return ['job' => $this->jobs->save($this->installer->confirm($job))->toArray()];
    }
}
