<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * The operation refers to something that does not exist. `detail`, when
 * given, is what the API says, such as the Content API's own wording for
 * an operation that mirrors it; otherwise it says the item does not exist.
 */
final class ResourceNotFound extends RuntimeException
{
    public function __construct(string $message = '', public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
