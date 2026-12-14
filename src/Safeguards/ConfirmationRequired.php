<?php

declare(strict_types=1);

namespace Croon\Safeguards;

use RuntimeException;

/**
 * A destructive call of an agent waits for its person's yes:
 * `consequence` says what it would do, in words that follow "wants to",
 * and `confirmation` stands for the call, to make it again with once they
 * agreed, within `expiresIn` seconds. The MCP server asks, or answers the
 * refusal `destructive_confirmation` with the code; the admin API, with
 * nobody to ask, never gets this far.
 */
final class ConfirmationRequired extends RuntimeException
{
    public const string REASON = 'destructive_confirmation';

    public function __construct(
        public readonly string $confirmation,
        public readonly int $expiresIn,
        public readonly string $consequence,
    ) {
        parent::__construct('The call waits for a person to confirm it.');
    }
}
