<?php

declare(strict_types=1);

namespace Croon\Operations;

use Croon\Validation\ValidationFailed;

/**
 * An operation with work that must not keep a database transaction open,
 * such as reading something over the network. The engine calls
 * `prepare()` once the call is allowed and before the transaction of
 * `execute()` begins, and hands `execute()` what it returns.
 */
interface PreparesAhead extends Operation
{
    /**
     * @param  object  $input  the object `parse()` returned
     * @return object the input `execute()` receives
     *
     * @throws ValidationFailed
     */
    public function prepare(object $input, OperationContext $context): object;
}
