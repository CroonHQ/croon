<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Deploys\DeployReportKey;
use Croon\Tests\Support\WebhookHarness;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a deploy as the fixture's admin and returns its ID and report path.
 *
 * @param  array<string, mixed>  $input
 * @return array{string, string}
 */
function reportingDeploy(WebhookHarness $hooks, array $input = []): array
{
    $created = $hooks->operation('deploys.create', $input + ['name' => 'Production site', 'url' => 'https://hooks.example.com/deploy/key-123']);
    $id = jsonText($created, 'deploy.id');

    return [$id, jsonText($hooks->operation('deploys.list'), 'deploys.0.reportPath')];
}

/**
 * Posts a report as a site's build would: a JSON body, form fields, or
 * nothing but the query string; with `$terminate`, also does the work
 * after the response.
 *
 * @param  array<string, string>  $fields
 */
function sendReport(WebhookHarness $hooks, string $path, array $fields, string $as = 'json', string $method = 'POST', bool $terminate = false): Response
{
    $application = new Application($hooks->container());
    $request = match ($as) {
        'json' => Request::create($path, $method, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode((object) $fields, JSON_THROW_ON_ERROR)),
        'form' => Request::create($path, $method, $fields),
        default => Request::create($path . '?' . http_build_query($fields), $method),
    };
    $response = $application->handle($request);

    if ($terminate) {
        $application->terminate($request);
    }

    return $response;
}

it('records builds a site reports, and deploys what a succeeded one carried', function (): void {
    $hooks = WebhookHarness::create();
    [, $path] = reportingDeploy($hooks);
    $hooks->clock->advance('PT1S');
    $hooks->news('Un');
    $hooks->news('Dos');
    $status = static fn(): mixed => json($hooks->operation('deploys.status'), 'deploys.0');

    expect($status())->toMatchArray(['pendingChanges' => 2, 'lastRun' => null, 'reported' => false]);

    // A build that came from elsewhere (a git push): Croon never ran it.
    $started = sendReport($hooks, $path, ['status' => 'started']);

    expect($started->getStatusCode())->toBe(200)
        ->and($started->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json($started, 'build'))->toMatchArray(['status' => 'building', 'source' => 'external', 'reason' => null])
        ->and($status())->toMatchArray(['pendingChanges' => 2, 'reported' => true])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'building', 'source' => 'external']);

    // A change while it builds is not in it.
    $hooks->clock->advance('PT1M');
    $hooks->news('Tres');
    $hooks->clock->advance('PT1M');
    sendReport($hooks, $path, ['status' => 'succeeded'], 'form');

    expect(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'deployed', 'source' => 'external'])
        ->and($status())->toMatchArray(['pendingChanges' => 1])
        ->and(json($hooks->operation('deploys.list'), 'deploys.0.lastReportAt'))->toBeString();

    // A failed build leaves what waits as it was, with its reason.
    sendReport($hooks, $path, ['status' => 'started'], 'query');
    sendReport($hooks, $path, ['status' => 'failed', 'reason' => '  npm run build exited with 1  ']);

    expect(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'build_failed', 'reason' => 'npm run build exited with 1'])
        ->and($status())->toMatchArray(['pendingChanges' => 1]);
});

it('tells the builds Croon started from those that came from elsewhere', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    $hooks->clock->advance('PT1S');
    $hooks->news('Un');
    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();
    // Published after the hook was called but before the build started:
    // the build reads it, so it is deployed.
    $hooks->news('Dos');
    $hooks->clock->advance('PT2M');

    expect(json(sendReport($hooks, $path, ['status' => 'started']), 'build.source'))->toBe('croon');

    // Published while it builds: it waits for the next build.
    $hooks->news('Tres');
    sendReport($hooks, $path, ['status' => 'succeeded']);

    expect(json($hooks->operation('deploys.status'), 'deploys.0'))->toMatchArray(['pendingChanges' => 1])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0.lastRun'))->toMatchArray(['status' => 'deployed', 'source' => 'croon']);

    // A run is followed by one build at most; one long after it is not its.
    expect(json(sendReport($hooks, $path, ['status' => 'started']), 'build.source'))->toBe('external');

    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();
    $hooks->clock->advance('PT16M');

    // A build that reports only its end is recorded too.
    expect(json(sendReport($hooks, $path, ['status' => 'succeeded']), 'build'))->toMatchArray(['status' => 'succeeded', 'source' => 'external']);
});

it('shows a call made after the latest build as the hook answered it', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    sendReport($hooks, $path, ['status' => 'succeeded']);
    $hooks->clock->advance('PT1M');
    $hooks->operation('deploys.run', ['id' => $id]);
    $lastRun = static fn(): mixed => json($hooks->operation('deploys.status'), 'deploys.0.lastRun.status');

    expect($lastRun())->toBe('sent');

    $hooks->deliver();

    // Received never claims the build is done: the count waits for its report.
    expect($lastRun())->toBe('received');

    $hooks->news('Un');
    $hooks->clock->advance('PT1M');
    sendReport($hooks, $path, ['status' => 'started']);

    expect($lastRun())->toBe('building');
});

it('refuses reports without the right key, for a deploy that does not exist, or with a status it does not know', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    $secret = $hooks->container()->config()->secret;
    $other = '019a8b7c-0000-7000-8000-000000000001';

    expect(sendReport($hooks, '/api/deploys/' . $id . '/reports/' . str_repeat('0', 40), ['status' => 'started'])->getStatusCode())->toBe(404)
        ->and(sendReport($hooks, '/api/deploys/' . $other . '/reports/' . DeployReportKey::of($secret, $id), ['status' => 'started'])->getStatusCode())->toBe(404)
        // The key of a deploy that does not exist is no deploy either.
        ->and(sendReport($hooks, DeployReportKey::path($secret, $other), ['status' => 'started'])->getStatusCode())->toBe(404)
        ->and(sendReport($hooks, $path, ['status' => 'started'], method: 'GET')->getStatusCode())->toBe(405);

    $missing = sendReport($hooks, $path, []);
    $unknown = sendReport($hooks, $path, ['status' => 'done']);

    expect($missing->getStatusCode())->toBe(422)
        ->and(json($missing, 'errors'))->toBe(['status' => 'required'])
        ->and(json($unknown, 'errors'))->toBe(['status' => 'invalid'])
        ->and(json(sendReport($hooks, $path, ['status' => 'failed', 'reason' => "Built \xFF"], 'form'), 'errors'))->toBe(['reason' => 'invalid'])
        ->and(json($hooks->operation('deploys.status'), 'deploys.0'))->toMatchArray(['lastRun' => null, 'reported' => false]);
});

it('never takes a received call for a deployed site once the site reports its builds', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    $hooks->clock->advance('PT1S');
    $hooks->news('Un');
    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();
    $pending = static fn(): mixed => json($hooks->operation('deploys.status'), 'deploys.0.pendingChanges');

    // Before any report, the hook's answer is all Croon knows.
    expect($pending())->toBe(0);

    sendReport($hooks, $path, ['status' => 'started']);
    sendReport($hooks, $path, ['status' => 'failed']);

    expect($pending())->toBe(1);

    $hooks->operation('deploys.run', ['id' => $id]);
    $hooks->deliver();

    expect($pending())->toBe(1);
});

it('keeps the report address private: derived, never stored, and only for admins', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    [$second] = reportingDeploy($hooks, ['name' => 'Staging site']);
    $key = substr($path, -40);
    $connection = $hooks->container()->connection();
    $stored = json_encode([
        $connection->fetchAll('SELECT * FROM ' . $connection->table('webhooks')),
        $connection->fetchAll('SELECT * FROM ' . $connection->table('operation_log')),
    ], JSON_THROW_ON_ERROR);
    sendReport($hooks, $path, ['status' => 'started']);

    expect($path)->toBe('/api/deploys/' . $id . '/reports/' . DeployReportKey::of($hooks->container()->config()->secret, $id))
        ->and(DeployReportKey::of($hooks->container()->config()->secret, $second))->not->toBe($key)
        ->and($stored)->not->toContain($key)
        ->and(json_encode($connection->fetchAll('SELECT * FROM ' . $connection->table('deploy_builds')), JSON_THROW_ON_ERROR))->not->toContain($key)
        ->and((string) $hooks->operation('deploys.status')->getContent())->not->toContain($key)
        ->and($hooks->operation('deploys.list', [], signIn($hooks->content->paths, createUser($hooks->content->paths, Role::Editor, 'editor@example.com')->email))->getStatusCode())->toBe(403);
});

it('deletes a deploy’s builds with it', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    sendReport($hooks, $path, ['status' => 'started']);
    $hooks->operation('deploys.delete', ['id' => $id]);
    $connection = $hooks->container()->connection();

    expect($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('deploy_builds')))->toBe(0)
        ->and(sendReport($hooks, $path, ['status' => 'succeeded'])->getStatusCode())->toBe(404);
});

it('tells webhooks how builds went', function (): void {
    $hooks = WebhookHarness::create();
    [$id, $path] = reportingDeploy($hooks);
    $hooks->webhook(['name' => 'Alerts', 'url' => 'https://hooks.example.com/alerts', 'events' => ['deploy.failed'], 'debounceSeconds' => 0]);
    $hooks->webhook(['name' => 'Every build', 'url' => 'https://hooks.example.com/log', 'events' => ['deploy.started', 'deploy.succeeded'], 'debounceSeconds' => 0]);

    sendReport($hooks, $path, ['status' => 'started']);
    sendReport($hooks, $path, ['status' => 'failed', 'reason' => 'Out of memory'], terminate: true);

    $byUrl = [];

    foreach ($hooks->transport->requests as $index => $request) {
        $byUrl[$request['url']][] = $hooks->sentEvents($index)[0] ?? [];
    }

    expect($byUrl['https://hooks.example.com/alerts'] ?? [])->toHaveCount(1)
        ->and($byUrl['https://hooks.example.com/alerts'][0])->toMatchArray([
            'event' => 'deploy.failed',
            'deploy' => ['id' => $id, 'name' => 'Production site'],
        ])
        ->and($byUrl['https://hooks.example.com/alerts'][0]['build'])->toMatchArray(['source' => 'external', 'reason' => 'Out of memory'])
        ->and(array_column($byUrl['https://hooks.example.com/log'] ?? [], 'event'))->toBe(['deploy.started']);
});

it('moves a webhook used as a build hook to Deploys, once confirmed by the admin', function (): void {
    $hooks = WebhookHarness::create();
    $webhook = $hooks->webhook(['name' => 'Netlify', 'url' => 'https://hooks.example.com/build_hooks/abc', 'payload' => 'empty']);

    $moved = $hooks->operation('webhooks.moveToDeploys', ['id' => $webhook]);

    expect($moved->getStatusCode())->toBe(200)
        ->and(json($moved, 'created'))->toBeTrue()
        ->and(json($moved, 'webhook.enabled'))->toBeFalse()
        ->and(json($hooks->operation('deploys.list'), 'deploys'))->toHaveCount(1)
        ->and(json($hooks->operation('deploys.list'), 'deploys.0'))->toMatchArray(['name' => 'Netlify', 'runOnPublish' => true, 'url' => 'https://hooks.example.com/…'])
        ->and(json($hooks->operation('webhooks.list'), 'webhooks.0.enabled'))->toBeFalse();

    // A publish now builds the site once, through the deploy.
    $hooks->news();
    $hooks->clock->advance('PT30S');

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->transport->requests)->toHaveCount(1)
        ->and($hooks->deliveries())->toBe([]);
});

it('moves a build hook webhook to the deploy that already calls its URL', function (): void {
    $hooks = WebhookHarness::create();
    [$deploy] = reportingDeploy($hooks, ['url' => 'https://hooks.example.com/build_hooks/abc']);
    $webhook = $hooks->webhook(['name' => 'Netlify', 'url' => 'https://hooks.example.com/build_hooks/abc', 'payload' => 'empty']);

    $moved = $hooks->operation('webhooks.moveToDeploys', ['id' => $webhook]);

    expect(json($moved, 'created'))->toBeFalse()
        ->and(json($moved, 'deploy.id'))->toBe($deploy)
        ->and(json($hooks->operation('deploys.list'), 'deploys'))->toHaveCount(1)
        ->and(json($hooks->operation('deploys.list'), 'deploys.0'))->toMatchArray(['name' => 'Production site', 'runOnPublish' => true]);
});

it('moves only webhooks used as build hooks', function (): void {
    $hooks = WebhookHarness::create();
    $json = $hooks->webhook();
    $headers = $hooks->webhook(['payload' => 'empty', 'headers' => [['name' => 'Authorization', 'value' => 'Bearer secret-token']]]);
    [$deploy] = reportingDeploy($hooks);
    $refused = $hooks->operation('webhooks.moveToDeploys', ['id' => $json]);

    expect($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('not_build_hook')
        ->and(json($hooks->operation('webhooks.moveToDeploys', ['id' => $headers]), 'reason'))->toBe('not_build_hook')
        ->and($hooks->operation('webhooks.moveToDeploys', ['id' => $deploy])->getStatusCode())->toBe(404)
        ->and(json($hooks->operation('deploys.list'), 'deploys'))->toHaveCount(1)
        ->and(json($hooks->operation('webhooks.list'), 'webhooks.0.enabled'))->toBeTrue();
});
