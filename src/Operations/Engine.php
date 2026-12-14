<?php

declare(strict_types=1);

namespace Croon\Operations;

use Closure;
use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use Croon\Database\Connection;
use Croon\Extension\ExtensionServices;
use Croon\Extension\PublicHttp;
use Croon\Safeguards\Confirmation;
use Croon\Safeguards\ConfirmationRequired;
use Croon\Safeguards\DestructiveGate;
use Croon\Support\Clock;
use Croon\Support\JsonObjects;
use Croon\Validation\ValidationFailed;
use LogicException;
use Throwable;

/**
 * Runs operations for every client, panel and agents alike: authorize, parse
 * the input, hold an agent's destructive call until its person confirmed it,
 * let the operation prepare what cannot wait inside a transaction, execute
 * in one, and log changes. An operation may run reading operations as its
 * actor (`OperationContext::read()`), through here too. Nothing changes the
 * structure or the content of an installation without passing through here.
 */
final readonly class Engine
{
    /**
     * @param  PublicHttp  $http  what operations reach the public internet with (`OperationContext::http()`)
     * @param  (Closure(Actor): ExtensionServices)|null  $services  what packages' operations are given for an actor (`OperationContext::services()`)
     */
    public function __construct(
        private Catalog $catalog,
        private Connection $connection,
        private OperationLog $log,
        private Clock $clock,
        private DestructiveGate $gate,
        private PublicHttp $http,
        private ?Closure $services = null,
    ) {}

    /**
     * @param  array<mixed>  $input  objects an array cannot tell from a list may come held (see `JsonObjects`); only an operation that takes content values (`KeepsJsonObjects`) is given them so
     * @param  Confirmation|null  $confirmation  from a client that can ask the person behind an agent; null from one that cannot
     * @return array<string, mixed>
     *
     * @throws UnknownOperation
     * @throws OperationDenied
     * @throws OperationConflict
     * @throws ConfirmationRequired
     * @throws ValidationFailed
     * @throws InvalidQuery
     * @throws ResourceNotFound
     * @throws OperationThrottled
     */
    public function run(Actor $actor, string $name, array $input, ?Confirmation $confirmation = null): array
    {
        $operation = $this->catalog->get($name);

        if (! $operation instanceof KeepsJsonObjects) {
            $input = array_map(JsonObjects::plain(...), $input);
        }

        $startedAt = hrtime(true);
        $now = $this->clock->now();
        $log = function (Outcome $outcome, ?string $error = null) use ($operation, $name, $actor, $input, $startedAt, $now): void {
            // Permission denials are logged for every operation.
            $denied = $outcome === Outcome::Rejected && in_array($error, ['forbidden', 'read_only'], true);
            $logged = $outcome === Outcome::Failed || $denied || ! $operation instanceof LogsItself;

            if ($operation->changesData() && $logged) {
                $logged = $operation instanceof MasksLoggedInput ? $operation->loggedInput($input) : array_map(JsonObjects::open(...), $input);
                $this->log->record($name, $actor, $outcome, $logged, intdiv(hrtime(true) - $startedAt, 1_000_000), $now, $error);
            }
        };
        // Rejections and failures are logged after the transaction rolled
        // back; a failing audit write must not hide the original error.
        $logQuietly = static function (Outcome $outcome, string $error) use ($log): void {
            try {
                $log($outcome, $error);
            } catch (Throwable) {
            }
        };

        $context = new OperationContext(
            $actor,
            $now,
            $this->http,
            $this->services === null ? null : ($this->services)($actor),
            fn(string $name, array $input): array => $this->read($actor, $name, $input),
        );

        try {
            $permission = $operation->permission();

            if ($permission !== null && ! $actor->can($permission)) {
                throw new OperationDenied('forbidden');
            }

            if ($operation->changesData() && $actor->readOnly) {
                throw new OperationDenied('read_only');
            }

            if ($operation instanceof ForPeople && $actor->type !== ActorType::User) {
                throw new OperationDenied('users_only');
            }

            $parsed = $operation->parse($input);
            $this->gate->pass($context, $operation, $input, $parsed, $confirmation);
            try {
                // What must not keep the transaction open happens before it.
                $prepared = $operation instanceof PreparesAhead ? $operation->prepare($parsed, $context) : $parsed;
                // A success is logged in the same transaction as the change, so
                // no change is ever saved without its audit entry.
                $result = $this->connection->transaction(static function () use ($operation, $prepared, $context, $log): array {
                    $result = $operation->execute($prepared, $context);
                    $log(Outcome::Succeeded);

                    return $result;
                });
            } catch (ValidationFailed $exception) {
                // After the rollback, so the trace it keeps stays.
                if ($operation instanceof RecordsRejection) {
                    try {
                        $operation->rejected($parsed, $context, $exception);
                    } catch (Throwable) {
                        // Recording the rejection is best effort: the caller
                        // still gets the validation errors it caused.
                    }
                }

                throw $exception;
            }
        } catch (OperationDenied $exception) {
            $logQuietly(Outcome::Rejected, $exception->reason);

            throw $exception;
        } catch (OperationConflict $exception) {
            $logQuietly(Outcome::Rejected, $exception->reason);

            throw $exception;
        } catch (ConfirmationRequired $exception) {
            $logQuietly(Outcome::Rejected, ConfirmationRequired::REASON);

            throw $exception;
        } catch (ValidationFailed $exception) {
            $logQuietly(Outcome::Rejected, 'invalid_input');

            throw $exception;
        } catch (OperationThrottled $exception) {
            $logQuietly(Outcome::Rejected, 'throttled');

            throw $exception;
        } catch (ResourceNotFound $exception) {
            $logQuietly(Outcome::Rejected, 'not_found');

            throw $exception;
        } catch (Throwable $exception) {
            $logQuietly(Outcome::Failed, $exception::class);

            throw $exception;
        }

        return $result;
    }

    /**
     * Runs a reading operation for another one, as the same actor
     * (`OperationContext::read()`), inside the caller's transaction, since
     * nested ones join it; its answer as a client decodes its JSON, every
     * object an array.
     *
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws LogicException for an operation that changes data
     */
    private function read(Actor $actor, string $name, array $input): array
    {
        if ($this->catalog->get($name)->changesData()) {
            throw new LogicException(sprintf('Operation "%s" changes data: only reading operations run inside another.', $name));
        }

        $answer = json_decode(json_encode($this->run($actor, $name, $input), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);

        return is_array($answer) ? array_filter($answer, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
