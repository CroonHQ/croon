<?php

declare(strict_types=1);

use Croon\Tests\Support\WebhookHarness;
use Croon\Users\Role;
use Croon\Webhooks\HttpResult;

/**
 * Adds a deploy as the fixture's admin and returns its ID.
 *
 * @param  array<string, mixed>  $input
 */
function addDeploy(WebhookHarness $hooks, array $input = []): string
{
    $response = $hooks->operation('deploys.create', $input + ['name' => 'Production site', 'url' => 'https://hooks.example.com/deploy/key-123']);

    return jsonText($response, 'deploy.id');
}

/**
 * Signs in a person whose custom role has only `$permissions`, and returns
 * their session.
 *
 * @param  list<string>  $permissions
 */
function deployerSession(WebhookHarness $hooks, array $permissions): string
{
    $role = jsonText($hooks->operation('roles.create', [
        'name' => 'Publishers',
        'permissions' => $permissions,
        'scope' => ['models' => null, 'locales' => null],
    ]), 'role.id');
    createUser($hooks->content->paths, $role, 'publisher@example.com');

    return signIn($hooks->content->paths, 'publisher@example.com');
}

it('adds deploys and lists them with their URL masked', function (): void {
    $hooks = WebhookHarness::create();
    $created = $hooks->operation('deploys.create', ['name' => 'Production site', 'url' => 'https://hooks.example.com/v1/integrations/deploy/prj_123/key-456']);

    expect($created->getStatusCode())->toBe(200)
        ->and(json($created, 'deploy'))->toMatchArray([
            'name' => 'Production site',
            'url' => 'https://hooks.example.com/…',
            'urlUnreadable' => false,
            'pendingChanges' => 0,
            'lastRun' => null,
        ]);

    $list = $hooks->operation('deploys.list');

    expect(json($list, 'deploys'))->toHaveCount(1)
        ->and(json($list, 'deploys.0.name'))->toBe('Production site')
        // A deploy is not a webhook: it never shows among them.
        ->and(json($hooks->operation('webhooks.list'), 'webhooks'))->toBe([]);
});

it('validates deploy settings', function (): void {
    $hooks = WebhookHarness::create();

    $response = $hooks->operation('deploys.create', ['name' => ' ', 'url' => 'ftp://example.com', 'events' => [], 'mode' => 'automatic', 'allowPrivateNetwork' => 'yes']);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'events' => 'unknown',
            'mode' => 'unknown',
            'name' => 'required',
            'url' => 'invalid',
            'allowPrivateNetwork' => 'invalid',
        ])
        ->and(json($hooks->operation('deploys.create', ['name' => 'Site', 'url' => 'https://169.254.169.254/latest']), 'errors'))
        ->toBe(['url' => 'private_network'])
        ->and(json($hooks->operation('deploys.update', ['id' => 'nope']), 'errors'))->toBe(['id' => 'invalid'])
        ->and($hooks->operation('deploys.run', ['id' => '019a8b7c-0000-7000-8000-000000000001'])->getStatusCode())->toBe(404);
});

it('updates and deletes deploys with their runs', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $lookups = $hooks->resolver->lookups;

    $updated = $hooks->operation('deploys.update', ['id' => $id, 'name' => 'Staging site']);

    expect(json($updated, 'deploy'))->toMatchArray(['name' => 'Staging site', 'url' => 'https://hooks.example.com/…'])
        ->and($hooks->resolver->lookups)->toBe($lookups);

    $hooks->operation('deploys.run', ['id' => $id]);

    expect($hooks->operation('deploys.delete', ['id' => $id])->getStatusCode())->toBe(200)
        ->and(json($hooks->operation('deploys.list'), 'deploys'))->toBe([])
        ->and($hooks->container()->connection()->fetchValue('SELECT COUNT(*) FROM ' . $hooks->container()->connection()->table('webhook_deliveries')))->toBe(0)
        ->and($hooks->operation('deploys.update', ['id' => $id, 'name' => 'Gone'])->getStatusCode())->toBe(404);
});

it('runs a deploy with an empty POST and reports that the hook received it', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);

    $run = $hooks->operation('deploys.run', ['id' => $id]);

    expect(json($run, 'deploy'))->toMatchArray(['id' => $id, 'name' => 'Production site'])
        ->and(json($run, 'deploy.lastRun.status'))->toBe('sent')
        ->and($hooks->deliver())->toBe(1);

    $request = $hooks->transport->requests[0];

    expect($request['url'])->toBe('https://hooks.example.com/deploy/key-123')
        ->and($request['body'])->toBe('')
        ->and($request['headers']['X-Croon-Event'])->toBe('deploy.run')
        ->and(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'received', 'statusCode' => 200, 'error' => null]);

    // A failed call is retried, and says so meanwhile.
    $hooks->transport->answer(new HttpResult(500, 10, 'boom'));
    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();

    expect(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'failed', 'statusCode' => 500, 'error' => 'http_error'])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0.lastRun.nextAttemptAt'))->toBeString()
        // Deploys' runs stay out of the webhooks' deliveries.
        ->and($hooks->deliveries())->toBe([]);
});

it('runs on changes only when it runs on every publish', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $hooks->clock->advance('PT1S');
    $hooks->news();
    $hooks->clock->advance('PT1H');

    expect($hooks->deliver())->toBe(0)
        ->and($hooks->transport->requests)->toBe([])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0'))->toMatchArray(['lastRun' => null, 'pendingChanges' => 1]);

    $updated = $hooks->operation('deploys.update', ['id' => $id, 'runOnPublish' => true]);

    expect(json($updated, 'deploy.runOnPublish'))->toBeTrue()
        ->and(json($hooks->operation('deploys.update', ['id' => $id, 'runOnPublish' => 'yes']), 'errors'))->toBe(['runOnPublish' => 'invalid']);

    // A burst of changes makes one run, after the wait.
    $first = $hooks->news('Un');
    $second = $hooks->news('Dos');
    $hooks->operation('records.unpublish', ['id' => $first]);
    $hooks->operation('records.delete', ['id' => $second]);
    $hooks->news('Esborrany', publish: false);
    $hooks->clock->advance('PT29S');

    expect($hooks->deliver())->toBe(0);

    $hooks->clock->advance('PT1S');

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->transport->requests)->toHaveCount(1)
        ->and($hooks->transport->requests[0]['body'])->toBe('')
        ->and($hooks->transport->requests[0]['url'])->toBe('https://hooks.example.com/deploy/key-123')
        ->and(json($hooks->operation('deploys.status'), 'deploys.0'))->toMatchArray(['pendingChanges' => 0])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0.lastRun.status'))->toBe('received')
        // Its runs stay out of the webhooks' deliveries.
        ->and($hooks->deliveries())->toBe([]);

    // Run now while a run on publish waits sends that one at once.
    $hooks->news('Tres');
    $hooks->operation('deploys.run', ['id' => $id]);

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->container()->connection()->fetchValue('SELECT COUNT(*) FROM ' . $hooks->container()->connection()->table('webhook_deliveries')))->toBe(2);

    // Turned off, changes wait for someone again.
    $hooks->operation('deploys.update', ['id' => $id, 'runOnPublish' => false]);
    $hooks->news('Quatre');
    $hooks->clock->advance('PT1M');

    expect($hooks->deliver())->toBe(0);
});

it('runs on every publish for scheduled publications too', function (): void {
    $hooks = WebhookHarness::create();
    addDeploy($hooks, ['runOnPublish' => true]);
    $id = $hooks->news(publish: false);
    $hooks->operation('records.schedule', ['id' => $id, 'publishAt' => $hooks->clock->now()->modify('+1 hour')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')]);
    $hooks->clock->advance('PT2H');

    expect($hooks->container()->scheduleRunner()->run()->done)->toBe(1);

    $hooks->clock->advance('PT30S');

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->transport->requests)->toHaveCount(1);
});

it('reuses a run not attempted yet instead of queueing a second one', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);

    $first = $hooks->operation('deploys.run', ['id' => $id]);
    $second = $hooks->operation('deploys.run', ['id' => $id]);

    expect($first->getStatusCode())->toBe(200)
        ->and($second->getStatusCode())->toBe(200)
        ->and($hooks->container()->connection()->fetchValue('SELECT COUNT(*) FROM ' . $hooks->container()->connection()->table('webhook_deliveries')))->toBe(1)
        ->and($hooks->deliver())->toBe(1)
        ->and($hooks->transport->requests)->toHaveCount(1);

    // Once the hook was called, running again calls it again.
    $hooks->operation('deploys.run', ['id' => $id]);

    expect($hooks->deliver())->toBe(1);
});

it('counts the changes sites see since the last received run', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $hooks->clock->advance('PT1S');
    $first = $hooks->news('Un');
    $hooks->news('Dos');
    $hooks->news('Esborrany', publish: false);
    $hooks->operation('records.unpublish', ['id' => $first]);
    $pending = static fn(): mixed => json($hooks->operation('deploys.status'), 'deploys.0.pendingChanges');

    expect($pending())->toBe(3);

    // A failed run leaves them pending; a received one clears them.
    $hooks->transport->answer(new HttpResult(500, 10));
    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();

    expect($pending())->toBe(3);

    $hooks->clock->advance('PT1M');
    $hooks->deliver();

    expect($pending())->toBe(0);

    // A change in the same second as the run, after it started, still waits.
    $hooks->news('Tres');

    expect($pending())->toBe(1)
        ->and(json($hooks->operation('deploys.list'), 'deploys.0.pendingChanges'))->toBe(1);
});

it('never exposes the build hook URL', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $hooks->operation('deploys.update', ['id' => $id, 'url' => 'https://hooks.example.com/deploy/key-789']);
    $hooks->operation('deploys.run', ['id' => $id]);
    $connection = $hooks->container()->connection();
    $responses = implode("\n", array_map(
        static fn(string $operation): string => (string) $hooks->operation($operation)->getContent(),
        ['deploys.list', 'deploys.status', 'webhooks.list', 'webhooks.deliveries'],
    ));
    $log = json_encode($connection->fetchAll('SELECT input, error FROM ' . $connection->table('operation_log') . " WHERE operation LIKE 'deploys.%'"), JSON_THROW_ON_ERROR);
    $stored = json_encode($connection->fetchAll('SELECT * FROM ' . $connection->table('webhooks')), JSON_THROW_ON_ERROR);

    expect($responses)->not->toContain('key-123')
        ->and($responses)->not->toContain('key-789')
        ->and(json($hooks->operation('deploys.list'), 'deploys.0.url'))->toBe('https://hooks.example.com/…')
        ->and($log)->not->toContain('key-123')
        ->and($log)->not->toContain('key-789')
        ->and($log)->toContain('hooks.example.com')
        ->and($stored)->not->toContain('key-789');
});

it('lets those who may trigger deploys run them and read where they stand, but not configure them', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $publisher = deployerSession($hooks, ['deploys.trigger']);

    expect($hooks->operation('deploys.run', ['id' => $id], $publisher)->getStatusCode())->toBe(200)
        ->and(json($hooks->operation('deploys.status', [], $publisher), 'deploys.0'))->toMatchArray(['id' => $id, 'name' => 'Production site'])
        ->and(json($hooks->operation('deploys.status', [], $publisher), 'deploys.0'))->not->toHaveKey('url');

    foreach (['deploys.list' => [], 'deploys.create' => ['name' => 'Mine', 'url' => 'https://hooks.example.com/x'], 'deploys.update' => ['id' => $id, 'name' => 'Mine'], 'deploys.delete' => ['id' => $id]] as $operation => $input) {
        expect($hooks->operation($operation, $input, $publisher)->getStatusCode())->toBe(403);
    }
});

it('lets editors and developers deploy the site by default, but not set it up', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    createUser($hooks->content->paths, Role::Editor, 'editor@example.com');
    createUser($hooks->content->paths, Role::Developer, 'dev@example.com');

    foreach (['editor@example.com', 'dev@example.com'] as $email) {
        $session = signIn($hooks->content->paths, $email);

        expect($hooks->operation('deploys.run', ['id' => $id], $session)->getStatusCode())->toBe(200)
            ->and($hooks->operation('deploys.status', [], $session)->getStatusCode())->toBe(200)
            ->and($hooks->operation('deploys.list', [], $session)->getStatusCode())->toBe(403)
            ->and($hooks->operation('deploys.create', ['name' => 'Mine', 'url' => 'https://hooks.example.com/x'], $session)->getStatusCode())->toBe(403);
    }
});

it('denies running deploys and reading their status without the permission', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $writer = deployerSession($hooks, ['content.manage']);

    expect($hooks->operation('deploys.run', ['id' => $id], $writer)->getStatusCode())->toBe(403)
        ->and($hooks->operation('deploys.status', [], $writer)->getStatusCode())->toBe(403)
        ->and($hooks->transport->requests)->toBe([]);
});

it('keeps deploys out of the webhook operations', function (): void {
    $hooks = WebhookHarness::create();
    $id = addDeploy($hooks);
    $hooks->operation('deploys.run', ['id' => $id]);
    $delivery = $hooks->container()->connection()->fetchValue('SELECT id FROM ' . $hooks->container()->connection()->table('webhook_deliveries'));

    foreach (['webhooks.update' => ['id' => $id, 'name' => 'Hijacked'], 'webhooks.test' => ['id' => $id], 'webhooks.delete' => ['id' => $id], 'webhooks.redeliver' => ['id' => $delivery]] as $operation => $input) {
        expect($hooks->operation($operation, $input)->getStatusCode())->toBe(404);
    }
});
