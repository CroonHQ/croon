<?php

declare(strict_types=1);

namespace Croon\Database;

use Croon\Log\ErrorLogLogger;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Work a transaction defers until it commits, such as files that must
 * match what the database keeps: run once the transaction commits, and
 * dropped when it rolls back. The one mutable part of a connection, so the
 * connection itself stays readonly.
 */
final class CommitCallbacks
{
    /** @var list<callable(): void> */
    private array $callbacks = [];

    public function __construct(
        private readonly LoggerInterface $logger = new ErrorLogLogger(),
    ) {}

    /**
     * @param  callable(): void  $callback
     */
    public function add(callable $callback): void
    {
        $this->callbacks[] = $callback;
    }

    /**
     * Runs what was deferred, in order, and forgets it. The commit already
     * stands, so one that fails is logged and the rest still run, instead
     * of reporting a saved change as failed.
     */
    public function run(): void
    {
        $callbacks = $this->callbacks;
        $this->callbacks = [];

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $this->logger->error('Work deferred until after a commit failed; the commit stands.', ['exception' => $exception]);
            }
        }
    }

    public function clear(): void
    {
        $this->callbacks = [];
    }
}
