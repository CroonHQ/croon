<?php

declare(strict_types=1);

namespace Croon\Operations;

use Croon\Validation\ValidationFailed;

/**
 * An operation that keeps a trace of some refusals, such as a wrong
 * current password counted toward a throttle. The engine calls it after
 * the refused run's transaction rolled back, so the trace stays.
 */
interface RecordsRejection extends Operation
{
    /**
     * @param  object  $input  the object `parse()` returned
     */
    public function rejected(object $input, OperationContext $context, ValidationFailed $exception): void;
}
