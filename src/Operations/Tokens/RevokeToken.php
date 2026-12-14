<?php

declare(strict_types=1);

namespace Croon\Operations\Tokens;

use Croon\Auth\Access;
use Croon\Auth\ApiToken;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Users\Roles;
use Croon\Validation\Input;

/**
 * Deletes an API token: requests with its secret stop working at once. Like
 * creating one, revoking needs access that includes the token's role, so a
 * developer cannot cut off an admin's integrations.
 */
final readonly class RevokeToken implements Destructive
{
    public function __construct(
        private ApiTokenRepository $tokens,
        private Roles $roles,
        private LiveSchema $schema,
    ) {}

    public function name(): string
    {
        return 'tokens.revoke';
    }

    public function permission(): Permission
    {
        return Permission::ManageTokens;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes an API token so requests with its secret stop working at once. Needs access that includes the token\'s role, otherwise it is refused with `role_too_high`.',
            Shape::object([
                'id' => Shape::uuid('ID of the token.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof RevokeTokenInput);
        $token = $this->revocable($input->id, $context);

        return sprintf('revoke the API token “%s”, so requests with its secret stop working', $token->name);
    }

    public function parse(array $input): RevokeTokenInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new RevokeTokenInput((string) $id);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RevokeTokenInput);

        $token = $this->revocable($input->id, $context);
        $this->tokens->revoke($token->id);

        return ['revoked' => $input->id];
    }

    /**
     * The token `$id`, once the actor's access covers its role.
     *
     * @throws ResourceNotFound
     * @throws OperationDenied `role_too_high`
     */
    private function revocable(string $id, OperationContext $context): ApiToken
    {
        $token = $this->tokens->find($id) ?? throw new ResourceNotFound(sprintf('API token "%s" does not exist.', $id));
        $schema = $this->schema->load();
        $access = $this->roles->access($token->role) ?? Access::none();

        if (! $context->actor->access->within($schema)->includes($access->within($schema))) {
            throw new OperationDenied('role_too_high');
        }

        return $token;
    }
}
