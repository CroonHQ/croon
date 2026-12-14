<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\Auth\DestructiveCalls;
use Croon\OAuth\AuthorizationCodes;
use Croon\OAuth\OAuthClients;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Users\Roles;
use Croon\Users\SignInLimit;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Records a person's yes to connecting an agent and answers where to send
 * their browser: back to the client, with a code it exchanges for tokens.
 * The person chooses the role the agent works with, never above their
 * own, and only the administrator's without a team (`SignInLimit`); if
 * that role later shrinks so does the agent's. They also choose what it
 * does with destructive operations: ask them first, or never. Running
 * them without asking is for API tokens of automation, never for an
 * agent connected this way.
 */
final readonly class AuthorizeConnection extends ConnectionOperation
{
    public function __construct(
        OAuthClients $clients,
        string $issuer,
        string $resource,
        private AuthorizationCodes $codes,
        private Roles $roles,
        private LiveSchema $schema,
        private SignInLimit $limit,
    ) {
        parent::__construct($clients, $issuer, $resource);
    }

    public function name(): string
    {
        return 'connections.authorize';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Connects an agent after its OAuth authorization request, with a role of yours or a lesser one, and returns the address to send the browser back to. For the panel\'s authorization page; only people may run it (`users_only`).',
            Shape::object(self::requestProperties() + [
                'role' => Shape::string('ID of the role the agent works with; never more access than your own role. Without Croon Pro, only `admin` (`pro_required`).'),
                'destructive' => Shape::enum('What the agent does with destructive operations outside development: ask you first (the default), or never.', ['ask', 'never'])->optional(),
            ]),
        );
    }

    public function parse(array $input): ConnectionRequestInput
    {
        $reader = new Input($input);
        $request = self::request($reader, $input);
        $role = $reader->matching('role', Roles::idPattern());
        $destructive = array_key_exists('destructive', $input) ? $reader->enum('destructive', DestructiveCalls::class) : DestructiveCalls::Ask;
        $reader->validate();

        if ($destructive === DestructiveCalls::Always) {
            throw new ValidationFailed(['destructive' => 'invalid']);
        }

        return new ConnectionRequestInput($request->clientId, $request->redirectUri, $request->codeChallenge, $request->state, $request->resource, $role, $destructive ?? DestructiveCalls::Ask);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ConnectionRequest);
        $request = $input->input;
        $this->limit->checkRole($request->role);
        $access = $this->roles->access($request->role) ?? throw new ValidationFailed(['role' => 'unknown']);
        $schema = $this->schema->load();

        if (! $context->actor->access->within($schema)->includes($access->within($schema))) {
            throw new OperationDenied('role_too_high');
        }

        $code = $this->codes->issue($input->client, $request->redirectUri, $request->codeChallenge, $context->personId(), $request->role, $request->destructive, $context->now);

        return ['redirect' => $this->answer($request, ['code' => $code])];
    }
}
