<?php

declare(strict_types=1);

namespace Croon\Operations;

use Croon\Auth\Permission;
use Croon\Validation\ValidationFailed;

/**
 * One action of the admin API, the same for the panel and for agents. The
 * engine authorizes it, parses its input, runs it in a transaction, and logs
 * it; the operation itself only declares its needs and does its work.
 *
 * `parse()` narrows its return type to the operation's input class, and
 * `execute()` receives that same object, or the one `prepare()` made of it
 * when the operation is a `PreparesAhead`.
 */
interface Operation
{
    /**
     * Stable public name, `<area>.<verb>`: it is the API path, the MCP tool
     * name, and the operation log entry.
     */
    public function name(): string;

    /**
     * Permission the actor needs, or null when any signed-in actor may run it.
     */
    public function permission(): ?Permission;

    /**
     * Whether the operation changes stored data. Read-only tokens may only run
     * operations that do not, and only changes are logged.
     */
    public function changesData(): bool;

    /**
     * What the operation does and the input it takes, for clients that
     * discover operations (`operations.describe`).
     */
    public function describe(): Description;

    /**
     * @param  array<mixed>  $input  decoded JSON request body
     *
     * @throws ValidationFailed
     */
    public function parse(array $input): object;

    /**
     * @param  object  $input  the object `parse()` returned, or `prepare()` for a `PreparesAhead`
     * @return array<string, mixed> JSON response body
     *
     * @throws OperationDenied
     * @throws ResourceNotFound
     */
    public function execute(object $input, OperationContext $context): array;
}
