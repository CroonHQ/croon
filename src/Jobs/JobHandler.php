<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Auth\Actor;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Validation\ValidationFailed;

/**
 * The work of one kind of job. `jobs.run`, `jobs.confirm`, and `jobs.cancel`
 * are the same for every kind; the handler does each batch and decides
 * whether a checked job may go on.
 */
interface JobHandler
{
    /**
     * Stable name stored with each job, such as `fields.convert`.
     */
    public function kind(): string;

    /**
     * Runs one batch of a job that is `checking` or `converting`, within
     * `$limits`, and returns it advanced (or in its next state).
     */
    public function run(Job $job, BatchLimits $limits): Job;

    /**
     * Moves a `checked` job to `converting` for `$actor`, or refuses.
     * `$options` is the rest of the input of `jobs.confirm`, which each
     * kind reads as it needs (a backup's name), and refuses when it does
     * not know it.
     *
     * @param  array<mixed>  $options
     *
     * @throws OperationConflict when what was checked no longer holds
     * @throws OperationDenied
     * @throws ValidationFailed when `$options` are not the kind's
     */
    public function confirm(Job $job, array $options, Actor $actor): Job;
}
