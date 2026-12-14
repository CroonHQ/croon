<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\Auth\Permission;
use Croon\OAuth\AgentConnection;
use Croon\OAuth\AgentConnections;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Users\UserRepository;

/**
 * Lists the agents connected by signing in, newest first: a person's own,
 * and everyone's for those who manage API tokens, who answer for what
 * agents may do here. Each comes with who connected it, its role, what it
 * does with destructive operations, and when it was last used. People
 * only.
 */
final readonly class ListConnections implements ForPeople
{
    public function __construct(
        private AgentConnections $connections,
        private UserRepository $users,
    ) {}

    public function name(): string
    {
        return 'connections.list';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the agents connected by signing in: your own, and everyone\'s if you manage API tokens. Only people may run it (`users_only`).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $personId = $context->personId();
        $all = $context->actor->can(Permission::ManageTokens);

        return ['connections' => array_map(
            fn(AgentConnection $connection): array => $connection->toArray() + [
                'userName' => $this->users->find($connection->userId)->name ?? '',
                'own' => $connection->userId === $personId,
            ],
            $this->connections->all($context->now, $all ? null : $personId),
        )];
    }
}
