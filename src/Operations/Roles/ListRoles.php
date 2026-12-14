<?php

declare(strict_types=1);

namespace Croon\Operations\Roles;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Users\RoleAdministration;
use Croon\Users\SignInLimit;

/**
 * Every role, built-in first: what it allows, how many people and API
 * tokens use it, and whether the actor may hand it out (`grantable`), as
 * people who create API tokens choose one; whether a role may get a new
 * list of languages (`languagesEditable`, with Croon Pro); and whether
 * there is a team (`team`, `SignInLimit`). Any person may read it (roles
 * hold no secrets); API tokens are refused (`users_only`), as for every
 * operation on people and roles.
 */
final readonly class ListRoles implements ForPeople
{
    public function __construct(
        private RoleAdministration $roles,
        private LiveSchema $schema,
        private SignInLimit $limit,
    ) {}

    public function name(): string
    {
        return 'roles.list';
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
            'Lists every role, built-in first, with what it allows, how many people and API tokens use it, and whether you may hand it out (`grantable`), and says whether a role may get a new list of languages (`languagesEditable`) and whether there is a `team` (Croon Pro; without one, new tokens get only the `admin` role). Only people may run it; API tokens are refused with `users_only`.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $context->personId();
        return [
            'roles' => $this->roles->list($this->schema->load(), $context->actor->access),
            'languagesEditable' => $this->roles->languagesEditable(),
            'team' => $this->limit->teamAllowed(),
        ];
    }
}
