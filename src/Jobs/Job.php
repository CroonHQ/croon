<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Support\Timestamp;
use UnexpectedValueException;

/**
 * Long work split into batches that each fit a shared host's time limit.
 * `kind` names the handler that runs it and `subject` what it works on
 * (such as a model ID); `checkpoint` is where the next batch starts, so an
 * interrupted job resumes where it stopped. `report` is public; `data` is
 * the handler's own working state. `error` is why the last run could not
 * advance, until one does (or why a failed job ended). `stale` says that
 * content its check read changed afterwards. `revision` is the stored copy
 * this one was read from.
 */
final readonly class Job
{
    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $subject,
        public JobState $state,
        public array $input,
        public ?string $checkpoint,
        public int $processed,
        public int $total,
        public array $report,
        public array $data,
        public ?string $error,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public int $revision = 0,
        public bool $stale = false,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Job row has no "%s".', $column));
        $number = static fn(string $column): int => is_numeric($row[$column] ?? null) ? (int) $row[$column] : 0;

        return new self(
            id: $text('id'),
            kind: $text('kind'),
            subject: $text('subject'),
            state: JobState::tryFrom($text('state')) ?? throw new UnexpectedValueException('Unknown job state.'),
            input: self::decode($text('input')),
            checkpoint: is_string($row['checkpoint'] ?? null) ? $row['checkpoint'] : null,
            processed: $number('processed'),
            total: $number('total'),
            report: self::decode($text('report')),
            data: self::decode($text('data')),
            error: is_string($row['error'] ?? null) ? $row['error'] : null,
            createdBy: $text('created_by'),
            createdAt: $text('created_at'),
            updatedAt: $text('updated_at'),
            revision: $number('revision'),
            stale: $number('stale') === 1,
        );
    }

    /**
     * The job after a batch: where the next one starts, how far it got, and
     * what it found. A batch that advances clears the last error.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $data
     */
    public function advanced(?string $checkpoint, int $processed, int $total, array $report, array $data): self
    {
        return new self($this->id, $this->kind, $this->subject, $this->state, $this->input, $checkpoint, $processed, $total, $report, $data, null, $this->createdBy, $this->createdAt, $this->updatedAt, $this->revision, $this->stale);
    }

    /**
     * The job in a new state, starting from the first item again when
     * `$restart` gives the new total.
     */
    public function withState(JobState $state, ?int $restart = null): self
    {
        return $restart === null
            ? new self($this->id, $this->kind, $this->subject, $state, $this->input, $this->checkpoint, $this->processed, $this->total, $this->report, $this->data, null, $this->createdBy, $this->createdAt, $this->updatedAt, $this->revision, $this->stale)
            : new self($this->id, $this->kind, $this->subject, $state, $this->input, null, 0, $restart, $this->report, [], null, $this->createdBy, $this->createdAt, $this->updatedAt, $this->revision, $this->stale);
    }

    public function withError(string $error): self
    {
        return new self($this->id, $this->kind, $this->subject, $this->state, $this->input, $this->checkpoint, $this->processed, $this->total, $this->report, $this->data, $error, $this->createdBy, $this->createdAt, $this->updatedAt, $this->revision, $this->stale);
    }

    /**
     * The job as stored after a save.
     */
    public function saved(string $updatedAt, int $revision): self
    {
        return new self($this->id, $this->kind, $this->subject, $this->state, $this->input, $this->checkpoint, $this->processed, $this->total, $this->report, $this->data, $this->error, $this->createdBy, $this->createdAt, $updatedAt, $revision, $this->stale);
    }

    /**
     * Public form for the admin API, without the handler's working state.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $iso = static fn(string $stored): string => Timestamp::parse($stored)->format('Y-m-d\TH:i:s\Z');

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'subject' => $this->subject,
            'state' => $this->state->value,
            'input' => (object) $this->input,
            'progress' => ['processed' => $this->processed, 'total' => max($this->total, $this->processed)],
            'report' => (object) $this->report,
            'stale' => $this->stale,
            'error' => $this->error,
            'createdBy' => $this->createdBy,
            'createdAt' => $iso($this->createdAt),
            'updatedAt' => $iso($this->updatedAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
