<?php

declare(strict_types=1);

namespace Croon\Operations;

use Closure;
use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use Croon\Extension\ExtensionServices;
use Croon\Extension\PublicHttp;
use DateTimeImmutable;
use LogicException;

/**
 * What an operation knows about the call it is running for.
 */
final readonly class OperationContext
{
    /**
     * The engines of the admin API and agents give `$http`, `$services`,
     * and `$reader`. They stay optional, as they were added after the
     * context, so a context made with an actor and a time alone (as a
     * test of the destructive gate makes one) keeps working.
     *
     * @param  PublicHttp|null  $http  requests to the public internet
     * @param  ExtensionServices|null  $services  what packages' operations are given
     * @param  (Closure(string, array<mixed>): array<string, mixed>)|null  $reader  runs a reading operation as `$actor` (`read()`)
     */
    public function __construct(
        public Actor $actor,
        public DateTimeImmutable $now,
        private ?PublicHttp $http = null,
        private ?ExtensionServices $services = null,
        private ?Closure $reader = null,
    ) {}

    /**
     * Requests to the public internet, guarded as webhooks are, for an
     * operation that reads something there (in `PreparesAhead::prepare()`,
     * outside the transaction).
     *
     * @throws LogicException in a context made without it, which the engine never does
     */
    public function http(): PublicHttp
    {
        return $this->http ?? throw new LogicException('This operation context has no outbound HTTP.');
    }

    /**
     * What the installation gives a package's operations: its settings and
     * private files, a signer, email, and the panel's address (see
     * `ExtensionServices`), recording changes to settings as the actor's.
     *
     * @throws LogicException in a context made without them, which the engines of the admin API and agents never do
     */
    public function services(): ExtensionServices
    {
        return $this->services ?? throw new LogicException('This operation context has no extension services.');
    }

    /**
     * Runs another operation of the admin API that changes nothing, such
     * as `records.list`, as this call's actor and through the engine: the
     * same permission, content scope, and validation as when the actor
     * calls it, so a package's operation reads the core's data with
     * exactly the access its caller has. It answers what that operation
     * answers, as a client decodes its JSON (every object an array), and
     * throws what it throws.
     *
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws LogicException for an operation that changes data, or in a context made without the engine
     */
    public function read(string $operation, array $input): array
    {
        $reader = $this->reader ?? throw new LogicException('This operation context cannot run other operations.');

        return $reader($operation, $input);
    }

    /**
     * The ID of the person acting, for what only people do (their own
     * account, creating API tokens). An operation that asks for it is
     * marked `ForPeople`, so the engine has refused anything else by then.
     *
     * @throws OperationDenied `users_only` for anything but a person
     */
    public function personId(): string
    {
        if ($this->actor->type !== ActorType::User) {
            throw new OperationDenied('users_only');
        }

        return $this->actor->id;
    }
}
