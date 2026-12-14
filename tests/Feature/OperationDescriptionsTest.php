<?php

declare(strict_types=1);

use Croon\Operations\ForPeople;
use Croon\Operations\Operation;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Croon\Validation\ValidationFailed;

/**
 * Names of the operations `operations.describe` lists for `$credentials`.
 *
 * @return list<string>
 */
function describedOperations(Croon\Paths $paths, string $credentials): array
{
    $operations = body(operation($paths, $credentials, 'operations.describe'))['operations'] ?? [];

    return is_array($operations) ? array_values(array_filter(array_column($operations, 'name'), is_string(...))) : [];
}

/**
 * Keys an operation refuses as `required` when it is sent no input.
 *
 * @return list<string>
 */
function requiredByParse(Operation $operation): array
{
    try {
        $operation->parse([]);
    } catch (ValidationFailed $exception) {
        $required = array_keys(array_filter($exception->errors, static fn(mixed $code): bool => $code === 'required'));
        sort($required);

        return array_map(strval(...), $required);
    }

    return [];
}

it('describes every operation in one or two sentences with an input schema', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $operations = testContainer($paths)->catalog('http://localhost')->all();

    expect(count($operations))->toBeGreaterThan(100);

    foreach ($operations as $operation) {
        $description = $operation->describe();
        $schema = json_decode(json_encode($description->input->toArray(), JSON_THROW_ON_ERROR), true);

        expect($description->summary)->toMatch('/^[A-Z][^\n]{20,400}\.\z/', $operation->name())
            ->and($schema)->toBeArray()
            ->and(is_array($schema) ? $schema['type'] ?? null : null)->toBe('object', $operation->name());
    }
});

it('names no operation like a file that web firewalls block', function (): void {
    // ModSecurity's core rules refuse an address holding one of these (rule 930130), as `account.profile.update` did.
    $blocked = ['.addressbook', '.coverage', '.credentials', '.env', '.forward', '.htaccess', '.idea', '.pass', '.profile', '.pwd', '.secrets'];

    foreach (testContainer(TemporaryInstallation::create(installed: true))->catalog('http://localhost')->all() as $operation) {
        $name = strtolower($operation->name());

        expect(array_filter($blocked, static fn(string $file): bool => str_contains($name, $file)))->toBe([], $name);
    }
});

it('requires in each schema what the operation refuses to go without', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    // Either date is enough for `records.schedule`, which names the first
    // one when it gets neither, and either `values` or `valuesUpload` for
    // `records.update`, which names `values`.
    $eitherOr = ['records.schedule' => ['publishAt'], 'records.update' => ['values']];
    $mismatches = [];

    foreach (testContainer($paths)->catalog('http://localhost')->all() as $operation) {
        $required = [...$operation->describe()->input->requiredProperties(), ...$eitherOr[$operation->name()] ?? []];
        $missing = array_diff(requiredByParse($operation), $required);

        if ($missing !== []) {
            $mismatches[$operation->name()] = array_values($missing);
        }
    }

    expect($mismatches)->toBe([]);
});

it('lists the operations an actor may run, with their input', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Editor, 'editor@example.com');
    $admin = signIn($paths);
    $everything = describedOperations($paths, $admin);
    $forEditor = describedOperations($paths, signIn($paths, 'editor@example.com'));
    $reader = operation($paths, $admin, 'tokens.create', ['name' => 'Reader', 'role' => 'developer', 'readOnly' => true]);
    $forReader = describedOperations($paths, jsonText($reader, 'secret'));
    $response = operation($paths, $admin, 'operations.describe');
    $sorted = $everything;
    sort($sorted);

    expect($everything)->toBe($sorted)
        ->toHaveCount(count(testContainer($paths)->catalog('http://localhost')->all()))
        ->toContain('operations.describe', 'models.create', 'records.create')
        ->and($forEditor)->toContain('records.create', 'operations.describe')
        ->and(array_intersect(['models.create', 'tokens.create', 'users.invite'], $forEditor))->toBe([])
        ->and($forReader)->toContain('schema.get', 'records.list')
        ->and(array_intersect(['records.create', 'models.create'], $forReader))->toBe([])
        ->and(json($response, 'operations.' . array_search('tokens.create', $everything, true)))->toBe([
            'name' => 'tokens.create',
            'summary' => 'Creates an API token for an agent or an integration and returns its secret, shown only this once.',
            'permission' => 'tokens.manage',
            'changesData' => true,
            'input' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Name that tells the token apart in the panel and the operation log.', 'maxLength' => 100],
                    'role' => ['type' => 'string', 'description' => 'ID of the role the token acts with, built-in (`admin`, `developer`, `editor`) or custom; never more access than your own role. Without Croon Pro, only `admin` (`pro_required`).'],
                    'readOnly' => ['type' => 'boolean', 'description' => 'True for a token that may only run operations that change no data. False by default.'],
                    'destructive' => ['type' => 'string', 'enum' => ['never', 'ask', 'always'], 'description' => 'What it does with destructive operations outside development: `ask` (the default) runs one once the person the agent works for confirmed it, `never` refuses them, `always` runs them at once, for automation such as a deployment.'],
                ],
                'required' => ['name', 'role'],
            ],
        ]);
});

it('offers the operations only people run to people alone, and refuses them to anything else', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $token = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');
    $forPeople = [];

    foreach (testContainer($paths)->catalog('http://localhost')->all() as $operation) {
        // What asks who the person is (`personId()`), in the class or those it extends, is for people.
        $asksForPerson = false;

        for ($class = new ReflectionClass($operation); $class !== false; $class = $class->getParentClass()) {
            $asksForPerson = $asksForPerson || str_contains((string) file_get_contents((string) $class->getFileName()), 'personId()');
        }

        expect($operation instanceof ForPeople)->toBe($asksForPerson, $operation->name());

        if ($operation instanceof ForPeople) {
            $forPeople[] = $operation->name();
            $refused = operation($paths, $token, $operation->name());

            expect([$refused->getStatusCode(), json($refused, 'reason')])->toBe([403, 'users_only'], $operation->name());
        }
    }

    expect($forPeople)->toContain('password.update', 'connections.authorize', 'tokens.create', 'users.invite', 'roles.list')
        ->and(array_intersect($forPeople, describedOperations($paths, $token)))->toBe([])
        ->and(array_diff($forPeople, describedOperations($paths, $admin)))->toBe([])
        ->and(describedOperations($paths, $token))->toContain('models.create', 'records.create', 'tokens.list', 'contentTokens.list');
});
