<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Jobs\FieldConversionJob;
use Croon\Jobs\Job;
use Croon\Jobs\JobHandlers;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Jobs\SchemaApplyJob;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\SchemaFiles;

/**
 * Confirms a checked job (`id`), which then starts changing data
 * (`converting`) when `jobs.run` processes it. The rest of the input goes
 * to the job's handler (applying schema changes takes `backup`). It may
 * refuse, for example when what was checked no longer holds.
 */
final readonly class ConfirmJob extends JobOperation implements Destructive
{
    public function __construct(
        JobRepository $jobs,
        JobHandlers $handlers,
        private SchemaFiles $files,
    ) {
        parent::__construct($jobs, $handlers);
    }

    public function name(): string
    {
        return 'jobs.confirm';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Confirms a checked job so that `jobs.run` starts changing data; refused with `not_checked` unless the job is checked. Other input goes to the handler of the job.',
            Shape::object([
                'id' => Shape::uuid('ID of the job.'),
                'backup' => Shape::any('For applying schema changes: true makes a backup first as part of applying, or the file name of a backup already made for this job; one of the two is needed outside development.')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof JobIdInput);
        $job = $this->job($input);

        return match ($job->kind) {
            FieldConversionJob::KIND => $this->conversion($job),
            SchemaApplyJob::KIND => self::applying($job),
            default => sprintf('start the job “%s”, which changes data', $job->kind),
        };
    }

    public function parse(array $input): JobIdInput
    {
        return new JobIdInput(parent::parse($input)->id, array_diff_key($input, ['id' => true]));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof JobIdInput);
        $job = $this->job($input, lock: true);

        if ($job->state !== JobState::Checked) {
            throw new OperationConflict('not_checked');
        }

        return ['job' => JobView::of($this->jobs->save($this->handlers->for($job)->confirm($job, $input->options, $context->actor)), $context->actor->access)];
    }

    /**
     * A field conversion: the field, its model, and how many records it rewrites.
     */
    private function conversion(Job $job): string
    {
        $from = is_array($job->input['from'] ?? null) ? $job->input['from'] : [];
        $label = is_string($from['label'] ?? null) ? $from['label'] : 'unknown';
        $model = $this->files->load()->model($job->subject);
        $field = sprintf('the field “%s”%s', $label, $model === null ? '' : sprintf(' of “%s”', $model->label));
        $records = sprintf('in %d %s', $job->total, $job->total === 1 ? 'record' : 'records');

        if (is_bool($job->input['localized'] ?? null)) {
            return sprintf('turn translation %s for %s %s', $job->input['localized'] ? 'on' : 'off', $field, $records);
        }

        $before = is_string($from['type'] ?? null) ? $from['type'] : 'its current type';
        $after = is_string($job->input['type'] ?? null) ? $job->input['type'] : 'another type';

        return sprintf('convert %s from %s to %s %s', $field, $before, $after, $records);
    }

    /**
     * Applying schema changes: how many changes, and the data work that goes with them.
     */
    private static function applying(Job $job): string
    {
        $count = static fn(string $key): int => is_array($job->report[$key] ?? null) ? count($job->report[$key]) : 0;
        $changes = $count('changes');
        $parts = $changes === 0 ? [] : [sprintf('apply %d pending schema %s', $changes, $changes === 1 ? 'change' : 'changes')];

        if ($count('migrations') > 0) {
            $parts[] = sprintf('run %d data %s', $count('migrations'), $count('migrations') === 1 ? 'migration' : 'migrations');
        }

        if ($count('seeders') > 0) {
            $parts[] = sprintf('run %d %s', $count('seeders'), $count('seeders') === 1 ? 'seeder' : 'seeders');
        }

        $last = array_pop($parts) ?? 'apply the pending schema changes';

        return $parts === [] ? $last : implode(', ', $parts) . ' and ' . $last;
    }
}
