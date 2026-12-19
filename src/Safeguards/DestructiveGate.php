<?php

declare(strict_types=1);

namespace Croon\Safeguards;

use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use Croon\Auth\DestructiveCalls;
use Croon\Config\Environment;
use Croon\Operations\Destructive;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use DateTimeImmutable;

/**
 * Stands between an agent and what cannot be undone. In staging and
 * production, an API token that calls a `Destructive` operation is held
 * as its token says (`DestructiveCalls`): refused, run at once, or, by
 * default, run only once the person the agent works for said yes to that
 * very call. The engine asks the gate for every call, so no client of the
 * admin API gets around it. In development agents work unhindered, and
 * people are never held.
 *
 * The yes is asked where the person is, in the agent's conversation: the
 * call is refused with a code (`destructive_confirmation`), the client asks,
 * and the call made again with the code runs. A client with nobody to
 * ask is told so (`confirmation_unavailable`). The yes comes back through
 * the client, so asking guards against an agent's mistakes, not against a
 * client that answers for the person: `never` is the setting that holds.
 */
final readonly class DestructiveGate
{
    /** How long "do not ask again" lasts, in seconds. */
    public const int GRANT_LIFETIME = 900;

    public function __construct(
        private ConfirmationCodes $codes,
        private ConfirmationGrants $grants,
        private Environment $environment,
    ) {}

    /**
     * Lets the call through or says why not.
     *
     * @param  array<mixed>  $input
     * @param  object  $parsed  the input as the operation parsed it
     * @param  Confirmation|null  $confirmation  null from a client that cannot ask anyone
     *
     * @throws ConfirmationRequired with the code to confirm the call with
     * @throws ResourceNotFound when what a call to confirm names does not exist
     * @throws OperationDenied `destructive_never`, `confirmation_unavailable`, or what the operation refuses the actor
     */
    public function pass(OperationContext $context, Operation $operation, array $input, object $parsed, ?Confirmation $confirmation): void
    {
        $actor = $context->actor;
        $now = $context->now;

        if (! $operation instanceof Destructive || ! $this->holds($actor, $operation) || $actor->destructive === DestructiveCalls::Always) {
            return;
        }

        if ($actor->destructive === DestructiveCalls::Never) {
            throw new OperationDenied('destructive_never');
        }

        if ($this->grants->active($actor->id, $operation->name(), $now)) {
            return;
        }

        if ($confirmation === null) {
            throw new OperationDenied('confirmation_unavailable');
        }

        if ($confirmation->code !== null && $this->codes->verifies($confirmation->code, $actor->id, $operation->name(), $input, $now)) {
            return;
        }

        throw new ConfirmationRequired(
            $this->codes->issue($actor->id, $operation->name(), $input, $now),
            ConfirmationCodes::LIFETIME,
            $operation->consequence($parsed, $context),
        );
    }

    /**
     * Records that the person does not want to be asked again, for a
     * while, about this operation from this token.
     */
    public function remember(Actor $actor, string $operation, DateTimeImmutable $now): void
    {
        $this->grants->give($actor->id, $operation, $now->modify(sprintf('+%d seconds', self::GRANT_LIFETIME)));
    }

    /**
     * Whether a call is one the gate asks the person about.
     */
    public function asks(Actor $actor, Operation $operation): bool
    {
        return $this->holds($actor, $operation) && $actor->destructive === DestructiveCalls::Ask;
    }

    /**
     * Whether a call is one the gate looks at: a token's, of a
     * destructive operation, outside development.
     */
    private function holds(Actor $actor, Operation $operation): bool
    {
        return $actor->type === ActorType::Token
            && $operation instanceof Destructive
            && $this->environment !== Environment::Development;
    }
}
