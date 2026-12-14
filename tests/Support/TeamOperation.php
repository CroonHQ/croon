<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Closure;
use Croon\Auth\Permission;
use Croon\Extension\People;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\Roles\RoleInput;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use stdClass;

/**
 * One of Croon Pro's operations on people and roles, as a test registers
 * it (`TeamPackage`): it runs the same `People` service Pro's does, so
 * Croon's tests set up people and roles through the API and test the
 * rules Croon keeps. Pro tests its own operations.
 */
final readonly class TeamOperation implements ForPeople
{
    /**
     * @param  Closure(People, array<mixed>, OperationContext): array<string, mixed>  $run
     */
    private function __construct(
        private string $name,
        private Closure $run,
    ) {}

    /**
     * The operations Pro registers.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $id = static function (array $input): string {
            $reader = new Input($input);
            $id = $reader->uuid('id');
            $reader->validate();

            return (string) $id;
        };

        return [
            new self('users.invite', static fn(People $people, array $input): array => $people->invite(
                is_string($input['email'] ?? null) ? $input['email'] : throw new ValidationFailed(['email' => 'required']),
                is_string($input['name'] ?? null) ? $input['name'] : '',
                is_string($input['role'] ?? null) ? $input['role'] : throw new ValidationFailed(['role' => 'required']),
            )),
            new self('users.reinvite', static fn(People $people, array $input): array => $people->reinvite($id($input))),
            new self('users.createResetLink', static fn(People $people, array $input): array => $people->resetLink($id($input))),
            new self('users.updateRole', static fn(People $people, array $input): array => $people->changeRole(
                $id($input),
                is_string($input['role'] ?? null) ? $input['role'] : throw new ValidationFailed(['role' => 'required']),
            )),
            new self('users.deactivate', static fn(People $people, array $input, OperationContext $context): array => $people->deactivate($id($input), $context->actor)),
            new self('users.reactivate', static fn(People $people, array $input): array => $people->reactivate($id($input))),
            new self('roles.create', static fn(People $people, array $input, OperationContext $context): array => $people->createRole(RoleInput::read($input, withId: false), $context->actor->access)),
            new self('roles.update', static fn(People $people, array $input, OperationContext $context): array => $people->updateRole(RoleInput::read($input, withId: true), $context->actor->access)),
            new self('roles.delete', static function (People $people, array $input) use ($id): array {
                $role = $id($input);
                $people->deleteRole($role);

                return ['deleted' => $role];
            }),
        ];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function permission(): Permission
    {
        return Permission::ManageUsers;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description('Pro\'s operation, as a test registers it.', Shape::object([]));
    }

    public function parse(array $input): object
    {
        $parsed = new stdClass();
        $parsed->input = $input;

        return $parsed;
    }

    public function execute(object $input, OperationContext $context): array
    {
        $values = $input instanceof stdClass && is_array($input->input ?? null) ? $input->input : [];
        $context->personId();

        return ($this->run)($context->services()->people(), $values, $context);
    }
}
