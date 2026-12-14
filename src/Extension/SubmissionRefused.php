<?php

declare(strict_types=1);

namespace Croon\Extension;

use RuntimeException;

/**
 * Values a form refused (`PublicRecords::submit()`), with the error codes
 * the admin API answers, keyed by API name (`email: required`), or by
 * `form` for one about the whole form (`form: converting` while its
 * values are being converted to a new field type). Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
final class SubmissionRefused extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The submission was refused.');
    }
}
