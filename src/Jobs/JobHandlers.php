<?php

declare(strict_types=1);

namespace Croon\Jobs;

use LogicException;

/**
 * Catalog of job handlers, by kind: the jobs that `jobs.*` operations run.
 * Jobs of other kinds, such as backups, have operations of their own,
 * with their own permission, and `jobs.*` treats them as missing.
 */
final readonly class JobHandlers
{
    /** @var array<string, JobHandler> */
    private array $handlers;

    /**
     * @param  list<JobHandler>  $handlers
     */
    public function __construct(array $handlers)
    {
        $byKind = [];

        foreach ($handlers as $handler) {
            if (isset($byKind[$handler->kind()])) {
                throw new LogicException(sprintf('Job kind "%s" is registered twice.', $handler->kind()));
            }

            $byKind[$handler->kind()] = $handler;
        }

        $this->handlers = $byKind;
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_keys($this->handlers);
    }

    public function handles(string $kind): bool
    {
        return isset($this->handlers[$kind]);
    }

    public function for(Job $job): JobHandler
    {
        return $this->handlers[$job->kind] ?? throw new LogicException(sprintf('No handler runs jobs of kind "%s".', $job->kind));
    }
}
