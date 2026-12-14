<?php

declare(strict_types=1);

namespace Croon\Operations\Tokens;

use Croon\Auth\ApiTokenRepository;
use Croon\Auth\DestructiveCalls;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Users\Roles;
use Croon\Users\SignInLimit;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Creates an API token for an agent or an integration with a `role`,
 * built-in or custom, and returns its secret, which is never shown again.
 * Only people create tokens, and never with more access than their own
 * role (permissions, models, actions, and languages), so a token cannot
 * extend its own access; if that role later shrinks, so does the token.
 * Without a team (`SignInLimit`), the role is the administrator's.
 * `destructive` says what the token does with destructive operations
 * outside development (`Croon\Safeguards\DestructiveGate`): ask the person
 * first, as agents' tokens do by default, never, or always, for
 * automation nobody watches.
 */
final readonly class CreateToken implements ForPeople
{
    public function __construct(
        private ApiTokenRepository $tokens,
        private Roles $roles,
        private LiveSchema $schema,
        private SignInLimit $limit,
    ) {}

    public function name(): string
    {
        return 'tokens.create';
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
            'Creates an API token for an agent or an integration and returns its secret, shown only this once.',
            Shape::object([
                'name' => Shape::string('Name that tells the token apart in the panel and the operation log.', maxLength: 100),
                'role' => Shape::string('ID of the role the token acts with, built-in (`admin`, `developer`, `editor`) or custom; never more access than your own role. Without Croon Pro, only `admin` (`pro_required`).'),
                'readOnly' => Shape::boolean('True for a token that may only run operations that change no data. False by default.')->optional(),
                'destructive' => Shape::enum('What it does with destructive operations outside development: `ask` (the default) runs one once the person the agent works for confirmed it, `never` refuses them, `always` runs them at once, for automation such as a deployment.', ['never', 'ask', 'always'])->optional(),
            ]),
        );
    }

    public function parse(array $input): CreateTokenInput
    {
        $reader = new Input($input);
        $name = $reader->text('name', maxLength: 100);
        $role = $reader->matching('role', Roles::idPattern());
        $readOnly = $reader->bool('readOnly');
        $destructive = array_key_exists('destructive', $input) ? $reader->enum('destructive', DestructiveCalls::class) : DestructiveCalls::Ask;
        $reader->validate();

        return new CreateTokenInput($name, $role, $readOnly, $destructive ?? DestructiveCalls::Ask);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateTokenInput);

        $creator = $context->personId();
        $this->limit->checkRole($input->role);
        $access = $this->roles->access($input->role) ?? throw new ValidationFailed(['role' => 'unknown']);

        $schema = $this->schema->load();

        if (! $context->actor->access->within($schema)->includes($access->within($schema))) {
            throw new OperationDenied('role_too_high');
        }

        [$token, $secret] = $this->tokens->create($input->name, $input->role, $input->readOnly, $input->destructive, $creator);

        return ['token' => $token->toArray(), 'secret' => $secret];
    }
}
