<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Operations\InvalidQuery;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\OperationThrottled;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\UnknownOperation;
use Croon\Safeguards\ConfirmationRequired;
use Croon\Schema\SchemaInvalid;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * How the engine's refusals are told to clients: one status, one sentence,
 * and the members of each error, the same for the admin API and for the
 * adapters over it.
 */
final class OperationProblem
{
    /**
     * The problem a refusal of the engine answers with, or null for an
     * error that is not one of its refusals.
     */
    public static function from(Throwable $exception): ?HttpError
    {
        return match (true) {
            $exception instanceof UnknownOperation => new HttpError(Response::HTTP_NOT_FOUND, 'This operation does not exist.'),
            $exception instanceof OperationDenied => new HttpError(
                Response::HTTP_FORBIDDEN,
                'You may not run this operation.',
                ['reason' => $exception->reason],
            ),
            $exception instanceof OperationConflict => new HttpError(
                Response::HTTP_CONFLICT,
                'This operation cannot run now.',
                ['reason' => $exception->reason, ...$exception->details],
            ),
            $exception instanceof ConfirmationRequired => new HttpError(
                Response::HTTP_CONFLICT,
                'This call waits for a person to confirm it.',
                ['reason' => ConfirmationRequired::REASON, 'consequence' => $exception->consequence, 'confirmation' => $exception->confirmation, 'expiresIn' => $exception->expiresIn],
            ),
            $exception instanceof ValidationFailed => new HttpError(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Some fields are invalid.',
                ['errors' => $exception->errors],
            ),
            $exception instanceof InvalidQuery => new HttpError(
                Response::HTTP_BAD_REQUEST,
                'Some query parameters are invalid.',
                ['errors' => $exception->errors],
            ),
            $exception instanceof OperationThrottled => new HttpError(
                Response::HTTP_TOO_MANY_REQUESTS,
                'Too many failed attempts. Try again later.',
                ['retryAfter' => $exception->retryAfter],
            ),
            $exception instanceof ResourceNotFound => new HttpError(
                Response::HTTP_NOT_FOUND,
                $exception->detail ?? 'The requested item does not exist.',
            ),
            $exception instanceof SchemaInvalid => new HttpError(
                Response::HTTP_CONFLICT,
                'The schema files are invalid; fix the files listed in schemaErrors.',
                ['schemaErrors' => $exception->errors, 'schemaErrorLines' => (object) $exception->lines],
            ),
            default => null,
        };
    }
}
