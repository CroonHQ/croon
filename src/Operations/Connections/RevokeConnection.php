<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\Auth\Permission;
use Croon\OAuth\AgentConnections;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Ends an agent's connection (`id`): its tokens stop working at once and
 * it has to be connected again. A person ends their own; those who manage
 * API tokens end anyone's. Someone else's answers as missing to the rest.
 * People only.
 */
final readonly class RevokeConnection implements ForPeople
{
    public function __construct(private AgentConnections $connections) {}

    public function name(): string
    {
        return 'connections.revoke';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Ends the connection of an agent that signed in, at once: your own, or anyone\'s if you manage API tokens. Only people may run it (`users_only`).',
            Shape::object(['id' => Shape::uuid('ID of the connection.')]),
        );
    }

    public function parse(array $input): ConnectionIdInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id') ?? '';
        $reader->validate();

        return new ConnectionIdInput($id);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ConnectionIdInput);
        $personId = $context->personId();
        $connection = $this->connections->find($input->id, $context->now);

        if ($connection === null || ($connection->userId !== $personId && ! $context->actor->can(Permission::ManageTokens))) {
            throw new ResourceNotFound(sprintf('Connection "%s" does not exist.', $input->id));
        }

        $this->connections->revoke($connection->id);

        return ['revoked' => $connection->id];
    }
}
