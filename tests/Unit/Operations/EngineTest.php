<?php

declare(strict_types=1);

use Croon\Auth\Actor;
use Croon\Auth\Permission;
use Croon\Container;
use Croon\Operations\Catalog;
use Croon\Operations\Description;
use Croon\Operations\Engine;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Croon\Validation\ValidationFailed;

/**
 * A changing operation that needs the schema permission, refuses any input,
 * and fails when executed.
 */
final readonly class BrokenOperation implements Operation
{
    public function name(): string
    {
        return 'test.break';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description('Fails on purpose.', Shape::none());
    }

    public function parse(array $input): NoInput
    {
        if ($input !== []) {
            throw new ValidationFailed(['input' => 'invalid']);
        }

        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        throw new RuntimeException('Broken on purpose.');
    }
}

function brokenEngine(Container $container): Engine
{
    return new Engine(new Catalog([new BrokenOperation()]), $container->connection(), $container->operationLog(), $container->clock, $container->destructiveGate(), $container->publicHttp());
}

it('logs failures and lets the original error through', function (): void {
    $container = new Container(TemporaryInstallation::create(installed: true));
    $actor = Actor::user(createUser($container->paths, Role::Admin), Role::Admin->access());

    expect(fn() => brokenEngine($container)->run($actor, 'test.break', []))->toThrow(RuntimeException::class, 'Broken on purpose.')
        ->and($container->operationLog()->latest(1)[0] ?? [])->toMatchArray(['outcome' => 'failed', 'error' => RuntimeException::class]);
});

it('authorizes before it validates', function (): void {
    $container = new Container(TemporaryInstallation::create(installed: true));
    $actor = Actor::user(createUser($container->paths, Role::Editor), Role::Editor->access());

    expect(fn() => brokenEngine($container)->run($actor, 'test.break', ['bad' => true]))->toThrow(OperationDenied::class);
});

/**
 * A reading operation that needs the schema permission and answers who
 * runs it.
 */
final readonly class WhoAmIOperation implements Operation
{
    public function name(): string
    {
        return 'test.whoami';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description('Answers the actor.', Shape::none());
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['actor' => $context->actor->id];
    }
}

/**
 * An operation any actor may run, which runs the one it is given as its
 * actor (`OperationContext::read()`).
 */
final readonly class ReadingOperation implements Operation
{
    public function name(): string
    {
        return 'test.read';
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
        return new Description('Runs another operation.', Shape::object(['operation' => Shape::string('Its name.')]));
    }

    public function parse(array $input): object
    {
        return (object) ['operation' => is_string($input['operation'] ?? null) ? $input['operation'] : ''];
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert(property_exists($input, 'operation') && is_string($input->operation));

        return $context->read($input->operation, []);
    }
}

function readingEngine(Container $container): Engine
{
    return new Engine(new Catalog([new BrokenOperation(), new WhoAmIOperation(), new ReadingOperation()]), $container->connection(), $container->operationLog(), $container->clock, $container->destructiveGate(), $container->publicHttp());
}

it('lets an operation run a reading one as its own actor', function (): void {
    $container = new Container(TemporaryInstallation::create(installed: true));
    $admin = createUser($container->paths, Role::Admin);
    $editor = Actor::user(createUser($container->paths, Role::Editor, 'editor@example.com'), Role::Editor->access());

    expect(readingEngine($container)->run(Actor::user($admin, Role::Admin->access()), 'test.read', ['operation' => 'test.whoami']))->toBe(['actor' => $admin->id])
        ->and(fn() => readingEngine($container)->run($editor, 'test.read', ['operation' => 'test.whoami']))->toThrow(OperationDenied::class);
});

it('runs no operation that changes data inside another', function (): void {
    $container = new Container(TemporaryInstallation::create(installed: true));
    $actor = Actor::user(createUser($container->paths, Role::Admin), Role::Admin->access());

    expect(fn() => readingEngine($container)->run($actor, 'test.read', ['operation' => 'test.break']))->toThrow(LogicException::class);
});
