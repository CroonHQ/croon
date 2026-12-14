<?php

declare(strict_types=1);

namespace Croon\License;

use RuntimeException;

/**
 * The license service did not activate a key. `reason` is the code of its
 * refusal when `refused` (such as `invalid_key` or `domains_full`), or why
 * it gave no answer (`unreachable`, `unavailable`), after which the
 * installation keeps what it had.
 */
final class LicenseFailed extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly bool $refused,
        string $message,
    ) {
        parent::__construct($message);
    }
}
