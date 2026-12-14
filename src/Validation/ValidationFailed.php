<?php

declare(strict_types=1);

namespace Croon\Validation;

use RuntimeException;

/**
 * Input that cannot be used, with one message key per invalid field path
 * (for example `admin.email` => `invalid`).
 */
final class ValidationFailed extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The submitted data is invalid.');
    }
}
