<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Backups\CroonTables;
use Croon\Backups\PrivateRows;
use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Support\SecretBox;
use Croon\Tests\Support\WebhookHarness;
use Croon\Users\Role;
use Croon\Webhooks\DeliveryRepository;
use Croon\Webhooks\HttpResult;
use Croon\Webhooks\Signature;
use Croon\Webhooks\WebhookQueue;
use Symfony\Component\HttpFoundation\Request;

it('creates webhooks and lists them without secrets or header values', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'headers' => [['name' => 'Authorization', 'value' => 'Bearer deploy-key']], 'models' => [$hooks->content->newsModel]]);

    $list = $hooks->operation('webhooks.list');

    expect(json($list, 'webhooks.0'))->toMatchArray([
        'name' => 'Build',
        'url' => 'https://hooks.example.com/…',
        'events' => ['record.published', 'record.unpublished', 'record.deleted'],
        'models' => [$hooks->content->newsModel],
        'payload' => 'json',
        'secret' => true,
        'headers' => ['Authorization'],
        'enabled' => true,
        'debounceSeconds' => 10,
        'unreadable' => [],
    ])
        ->and(json($list, 'events'))->toBe(['record.created', 'record.published', 'record.unpublished', 'record.deleted', 'record.rewritten', 'record.moved', 'schema.changed', 'deploy.started', 'deploy.succeeded', 'deploy.failed'])
        ->and($list->getContent())->not->toContain('/build')
        ->and($list->getContent())->not->toContain('a-very-long-signing-secret')
        ->and($list->getContent())->not->toContain('deploy-key');
});

it('validates webhook settings', function (): void {
    $hooks = WebhookHarness::create();

    $response = $hooks->operation('webhooks.create', [
        'name' => ' ',
        'url' => 'ftp://example.com',
        'events' => ['record.saved'],
        'payload' => 'xml',
        'secret' => 'short',
        'headers' => [['name' => 'Host', 'value' => 'x'], ['name' => 'X-Key', 'value' => "a\nb"]],
        'debounceSeconds' => 61,
        'extra' => true,
    ]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'extra' => 'unknown',
            'name' => 'required',
            'url' => 'invalid',
            'events' => 'invalid',
            'payload' => 'invalid',
            'secret' => 'too_short',
            'headers.0.name' => 'reserved',
            'headers.1.value' => 'invalid',
            'debounceSeconds' => 'invalid',
        ])
        ->and(json($hooks->operation('webhooks.create', ['name' => 'Hook', 'url' => 'https://user:pass@example.com', 'events' => []]), 'errors'))
        ->toBe(['url' => 'credentials', 'events' => 'required'])
        ->and(json($hooks->operation('webhooks.create', ['name' => 'Hook', 'url' => 'https://hooks.example.com', 'events' => ['record.published'], 'models' => ['m_aaaaaaaaaaaa']]), 'errors'))
        ->toBe(['models.0' => 'invalid_reference']);
});

it('refuses addresses on private networks unless the webhook allows them', function (string $url, array $addresses, string $error): void {
    $hooks = WebhookHarness::create();
    $hooks->resolver->hosts['internal.example.com'] = array_values(array_filter($addresses, is_string(...)));
    $input = ['name' => 'Hook', 'url' => $url, 'events' => ['record.published']];

    expect(json($hooks->operation('webhooks.create', $input), 'errors'))->toBe(['url' => $error])
        ->and($hooks->operation('webhooks.create', $input + ['allowPrivateNetwork' => true])->getStatusCode())
        ->toBe($error === 'private_network' ? 200 : 422);
})->with([
    'loopback name' => ['https://internal.example.com/hook', ['127.0.0.1'], 'private_network'],
    'private range' => ['https://internal.example.com/hook', ['10.0.0.8'], 'private_network'],
    'one private answer among public ones' => ['https://internal.example.com/hook', ['93.184.215.14', '192.168.1.2'], 'private_network'],
    'cloud metadata' => ['https://169.254.169.254/latest', [], 'private_network'],
    'IPv6 loopback' => ['https://[::1]/hook', [], 'private_network'],
    'IPv4-mapped IPv6' => ['https://[::ffff:127.0.0.1]/hook', [], 'private_network'],
    'unknown host' => ['https://nowhere.example.com/hook', [], 'unresolvable'],
    'NAT64' => ['https://internal.example.com/hook', ['64:ff9b::a00:1'], 'private_network'],
    'local NAT64' => ['https://internal.example.com/hook', ['64:ff9b:1::1'], 'private_network'],
    'site-local IPv6' => ['https://internal.example.com/hook', ['fec0::1'], 'private_network'],
    'IPv4-translated IPv6' => ['https://[::ffff:0:808:808]/hook', [], 'private_network'],
    'IPv6 multicast' => ['https://internal.example.com/hook', ['ff02::1'], 'private_network'],
    'IPv4 multicast' => ['https://224.0.0.251/hook', [], 'private_network'],
]);

it('takes only IP addresses and strict host names', function (string $url): void {
    $hooks = WebhookHarness::create();

    expect(json($hooks->operation('webhooks.create', ['name' => 'Hook', 'url' => $url, 'events' => ['record.published']]), 'errors'))->toBe(['url' => 'invalid']);
})->with(['https://0x7f.1/hook', 'https://127.1/hook', 'https://bad_host.example.com/', 'https://-a.example.com/']);

it('resolves the URL again only when it or the private network setting changes', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook();
    $lookups = $hooks->resolver->lookups;
    $hooks->operation('webhooks.update', ['id' => $id, 'name' => 'Renamed', 'enabled' => false, 'debounceSeconds' => 0]);

    expect($hooks->resolver->lookups)->toBe($lookups);

    $hooks->operation('webhooks.update', ['id' => $id, 'allowPrivateNetwork' => true]);
    $hooks->operation('webhooks.update', ['id' => $id, 'url' => 'https://hooks.example.com/other']);

    expect($hooks->resolver->lookups)->toBe($lookups + 2);
});

it('logs webhook URLs masked', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook(['url' => 'https://hooks.example.com/deploy/key-123?token=abc']);
    $hooks->operation('webhooks.update', ['id' => $id, 'url' => 'https://hooks.example.com/deploy/key-456']);
    $connection = $hooks->container()->connection();
    $inputs = array_column($connection->fetchAll('SELECT input FROM ' . $connection->table('operation_log') . " WHERE operation LIKE 'webhooks.%'"), 'input');
    $log = implode("\n", array_filter($inputs, is_string(...)));
    $stored = json_encode($connection->fetchAll('SELECT * FROM ' . $connection->table('webhooks')), JSON_THROW_ON_ERROR);
    $urls = array_map(static function (string $input): mixed {
        $data = json_decode($input, true);

        return is_array($data) ? $data['url'] ?? null : null;
    }, array_values(array_filter($inputs, is_string(...))));

    expect($urls)->toBe(['https://hooks.example.com/…', 'https://hooks.example.com/…'])
        ->and($log)->not->toContain('key-123')
        ->and($log)->not->toContain('key-456')
        ->and($stored)->not->toContain('key-456');
});

it('takes plain HTTP only to this machine, with its private network allowed', function (): void {
    $hooks = WebhookHarness::create();
    $input = ['name' => 'Local', 'events' => ['record.published'], 'allowPrivateNetwork' => true];

    expect($hooks->operation('webhooks.create', $input + ['url' => 'http://127.0.0.1:8600/hook'])->getStatusCode())->toBe(200)
        ->and(json($hooks->operation('webhooks.create', ['allowPrivateNetwork' => false] + $input + ['url' => 'http://localhost/hook']), 'errors'))->toBe(['url' => 'private_network'])
        ->and(json($hooks->operation('webhooks.create', $input + ['url' => 'http://hooks.example.com/build']), 'errors'))->toBe(['url' => 'https_required']);
});

it('leaves webhooks to admins', function (): void {
    $hooks = WebhookHarness::create();
    createUser($hooks->content->paths, Role::Developer, 'dev@example.com');
    $developer = signIn($hooks->content->paths, 'dev@example.com');

    foreach (['webhooks.list', 'webhooks.create', 'webhooks.deliveries', 'sync.settings.update'] as $operation) {
        expect($hooks->operation($operation, [], $developer)->getStatusCode())->toBe(403);
    }
});

it('stores secrets encrypted and keeps them out of the operation log and backups', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'headers' => [['name' => 'X-Deploy-Key', 'value' => 'deploy-key-123']]]);
    $connection = $hooks->container()->connection();
    $row = $connection->fetchAll('SELECT secret_encrypted, headers_encrypted, header_names FROM ' . $connection->table('webhooks'))[0];
    $log = json_encode($connection->fetchAll('SELECT input FROM ' . $connection->table('operation_log') . " WHERE operation = 'webhooks.create'"), JSON_THROW_ON_ERROR);

    $stored = json_encode($row, JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain('a-very-long-signing-secret')
        ->and($stored)->not->toContain('deploy-key-123')
        ->and($row['header_names'])->toBe('["X-Deploy-Key"]')
        ->and($log)->toContain('[redacted]')
        ->and($log)->not->toContain('a-very-long-signing-secret')
        ->and($log)->not->toContain('deploy-key-123')
        ->and(CroonTables::ALL)->toContain('webhooks', 'webhook_deliveries', 'content_changes', 'sync_state')
        ->and(PrivateRows::keepCondition('webhook_deliveries'))->toBeFalse()
        ->and(PrivateRows::keepCondition('webhooks'))->toBeNull();
});

it('keeps what another installation encrypted until all of it is entered again', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'headers' => [['name' => 'X-Key', 'value' => 'one']]]);
    $connection = $hooks->container()->connection();
    $table = $connection->table('webhooks');
    // As a backup restored on another installation: encrypted with another secret.
    $elsewhere = new SecretBox(str_repeat('b', 64), 'webhooks');
    $connection->execute("UPDATE {$table} SET url_encrypted = :url, secret_encrypted = :secret, headers_encrypted = :headers", [
        'url' => $elsewhere->encrypt('https://hooks.example.com/build', "webhooks/url/{$id}"),
        'secret' => $elsewhere->encrypt('a-very-long-signing-secret', "webhooks/secret/{$id}"),
        'headers' => $elsewhere->encrypt('{"X-Key":"one"}', "webhooks/headers/{$id}"),
    ]);
    $stored = static fn(): array => $connection->fetchAll("SELECT url_encrypted, secret_encrypted, headers_encrypted, header_names FROM {$table}")[0];
    $before = $stored();

    expect(json($hooks->operation('webhooks.list'), 'webhooks.0'))->toMatchArray([
        'unreadable' => ['url', 'secret', 'headers'],
        'url' => 'https://hooks.example.com/…',
        'secret' => true,
        'headers' => ['X-Key'],
    ]);

    $hooks->operation('webhooks.test', ['id' => $id]);
    $hooks->deliver();

    expect($hooks->transport->requests)->toBe([])
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'failed', 'error' => 'secrets_unreadable']);

    // Renaming or turning it off keeps the stored values as they are.
    $renamed = $hooks->operation('webhooks.update', ['id' => $id, 'name' => 'Renamed', 'enabled' => false]);

    expect(json($renamed, 'webhook'))->toMatchArray(['name' => 'Renamed', 'unreadable' => ['url', 'secret', 'headers']])
        ->and($stored())->toBe($before)
        ->and(json($hooks->operation('webhooks.update', ['id' => $id, 'secret' => 'another-long-signing-secret']), 'errors'))
        ->toBe(['url' => 'required', 'headers' => 'required'])
        ->and($stored())->toBe($before);

    $entered = $hooks->operation('webhooks.update', ['id' => $id, 'url' => 'https://hooks.example.com/new', 'secret' => 'another-long-signing-secret', 'headers' => []]);

    expect(json($entered, 'webhook'))->toMatchArray(['unreadable' => [], 'secret' => true, 'headers' => []]);
});

it('binds each encrypted value to its webhook and column', function (): void {
    $hooks = WebhookHarness::create();
    $first = $hooks->webhook(['secret' => 'a-very-long-signing-secret']);
    $hooks->webhook(['name' => 'Other']);
    $connection = $hooks->container()->connection();
    $table = $connection->table('webhooks');
    $secret = $connection->fetchValue("SELECT secret_encrypted FROM {$table} WHERE id = :id", ['id' => $first]);
    $connection->execute("UPDATE {$table} SET secret_encrypted = :secret, url_encrypted = :secret WHERE id <> :id", ['secret' => is_string($secret) ? $secret : '', 'id' => $first]);

    expect(json($hooks->operation('webhooks.list'), 'webhooks.1'))->toMatchArray(['name' => 'Other', 'unreadable' => ['url', 'secret']]);
});

it('queues deliveries in the transaction of the change', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 0]);
    $draft = $hooks->news(publish: false);
    $container = $hooks->container();
    $record = $container->records()->find($draft);
    $model = $container->schemaFiles()->load()->model($hooks->content->newsModel);
    assert($record !== null && $model !== null);

    try {
        $container->connection()->transaction(static function () use ($container, $record, $model): void {
            $container->records()->publish($record, $model, $container->schemaFiles()->load(), 'someone');

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
    }

    expect($hooks->deliveries())->toBe([])
        ->and($hooks->container()->changeLog()->after(0, true, 10))->toHaveCount(1);
});

it('signs JSON deliveries and sends the events of a record', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'debounceSeconds' => 0, 'headers' => [['name' => 'X-Team', 'value' => 'web']]]);
    $id = $hooks->news();

    expect($hooks->deliver())->toBe(1);

    $request = $hooks->transport->requests[0];
    $events = $hooks->sentEvents();
    $timestamp = (int) $request['headers']['X-Croon-Timestamp'];

    expect($request['url'])->toBe('https://hooks.example.com/build')
        ->and($request['address'])->toBe('93.184.215.14')
        ->and($request['headers'])->toMatchArray(['X-Team' => 'web', 'Content-Type' => 'application/json', 'X-Croon-Event' => 'record.published'])
        ->and(Signature::verify('a-very-long-signing-secret', $timestamp, $request['body'], $request['headers']['X-Croon-Signature']))->toBeTrue()
        ->and(Signature::verify('a-very-long-signing-secret', $timestamp + 1, $request['body'], $request['headers']['X-Croon-Signature']))->toBeFalse()
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray(['event' => 'record.published', 'record' => ['id' => $id, 'model' => 'news', 'locales' => null]])
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'succeeded', 'attempts' => 1, 'statusCode' => 200, 'responseExcerpt' => 'ok', 'events' => ['record.published']]);
});

it('sends an empty body to build hooks', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['payload' => 'empty', 'debounceSeconds' => 0]);
    $hooks->news();
    $hooks->deliver();

    expect($hooks->transport->requests[0]['body'])->toBe('')
        ->and($hooks->transport->requests[0]['headers'])->not->toHaveKey('Content-Type')
        ->and($hooks->transport->requests[0]['headers'])->not->toHaveKey('X-Croon-Signature');
});

it('coalesces a burst into one delivery after its debounce', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 10]);
    $first = $hooks->news('Un');
    $hooks->clock->advance('PT5S');
    $second = $hooks->news('Dos');
    $hooks->operation('records.unpublish', ['id' => $first]);

    expect($hooks->deliver())->toBe(0);

    $hooks->clock->advance('PT5S');

    expect($hooks->deliver())->toBe(1);

    $events = $hooks->sentEvents();

    expect(array_column($events, 'event'))->toBe(['record.published', 'record.published', 'record.unpublished'])
        // An unpublished record has no languages to list.
        ->and(array_map(static fn(array $event): array => array_keys(is_array($event['record'] ?? null) ? $event['record'] : []), $events))->toBe([['id', 'model', 'locales'], ['id', 'model', 'locales'], ['id', 'model']])
        ->and(array_column(array_column($events, 'record'), 'id'))->toBe([$first, $second, $first])
        ->and($hooks->transport->requests[0]['headers']['X-Croon-Event'])->toBe('record.published, record.unpublished');

    // Changes after the delivery went out start the next one.
    $hooks->news('Tres');

    expect($hooks->deliveries())->toHaveCount(2)
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'pending', 'eventCount' => 1]);
});

it('calls only the webhooks whose events and models match', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['name' => 'News', 'debounceSeconds' => 0, 'models' => [$hooks->content->newsModel]]);
    $hooks->webhook(['name' => 'Categories', 'debounceSeconds' => 0, 'models' => [$hooks->content->categoryModel]]);
    $hooks->webhook(['name' => 'Deletions', 'debounceSeconds' => 0, 'events' => ['record.deleted']]);
    $hooks->webhook(['name' => 'Off', 'debounceSeconds' => 0, 'enabled' => false]);
    $draft = $hooks->news('Esborrany', publish: false);
    $hooks->operation('records.delete', ['id' => $draft]);
    $published = $hooks->news();
    $hooks->operation('records.delete', ['id' => $published]);
    $hooks->deliver();

    $calls = array_map(static fn(int $index): array => array_column($hooks->sentEvents($index), 'event'), array_keys($hooks->transport->requests));

    // A draft's deletion changes nothing sites see.
    expect($calls)->toEqualCanonicalizing([['record.published', 'record.deleted'], ['record.deleted']]);
});

it('sends schema changes to webhooks that ask for them', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['schema.changed'], 'debounceSeconds' => 0]);
    $hooks->operation('fields.create', ['modelId' => $hooks->content->newsModel, 'apiKey' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle']);
    $hooks->deliver();

    $event = $hooks->sentEvents()[0] ?? [];

    expect($event['event'] ?? null)->toBe('schema.changed')
        ->and($event['schema'] ?? null)->toBe(['hash' => $hooks->container()->schemaFiles()->load()->hash()]);
});

it('retries failed deliveries with exponential backoff, then gives up', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 0]);
    $hooks->transport->answer(...array_fill(0, 6, new HttpResult(503, 40, 'Service Unavailable')));
    $hooks->news();

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'pending', 'attempts' => 1, 'statusCode' => 503, 'error' => 'http_error']);

    foreach (['PT59S' => 0, 'PT1S' => 1, 'PT4M' => 1, 'PT16M' => 1, 'PT64M' => 1, 'PT256M' => 1] as $wait => $sent) {
        $hooks->clock->advance($wait);

        expect($hooks->deliver())->toBe($sent);
    }

    expect($hooks->transport->requests)->toHaveCount(6)
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'failed', 'attempts' => 6, 'nextAttemptAt' => null]);

    $hooks->clock->advance('P1D');

    expect($hooks->deliver())->toBe(0);
});

it('records timeouts and refuses to follow DNS to a private address', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 0]);
    $hooks->transport->answer(new HttpResult(null, 5000, error: 'timeout'));
    $hooks->news();
    $hooks->deliver();

    expect($hooks->deliveries()[0])->toMatchArray(['status' => 'pending', 'error' => 'timeout', 'durationMs' => 5000]);

    // The host now points inside the network: never called, and not retried.
    $hooks->resolver->hosts['hooks.example.com'] = ['10.1.2.3'];
    $hooks->clock->advance('PT1M');
    $hooks->deliver();

    expect($hooks->transport->requests)->toHaveCount(1)
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'failed', 'error' => 'private_network']);
});

it('sends a test and redelivers finished deliveries once', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook(['enabled' => false]);
    $hooks->transport->answer(new HttpResult(500, 10, 'boom'), new HttpResult(204, 10));

    $test = $hooks->operation('webhooks.test', ['id' => $id], terminate: true);

    expect(json($test, 'delivery.status'))->toBe('pending')
        ->and($hooks->deliveries()[0])->toMatchArray(['test' => true, 'status' => 'failed', 'statusCode' => 500, 'events' => ['webhook.test']]);

    $deliveryId = jsonText($test, 'delivery.id');
    $again = $hooks->operation('webhooks.redeliver', ['id' => $deliveryId], terminate: true);

    expect(json($again, 'delivery.redeliveryOf'))->toBe($deliveryId)
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'succeeded', 'statusCode' => 204])
        ->and($hooks->sentEvents(1)[0]['event'] ?? null)->toBe('webhook.test');

    $pending = $hooks->container()->webhookQueue()->test($hooks->container()->webhooks()->find($id) ?? throw new LogicException());

    expect(json($hooks->operation('webhooks.redeliver', ['id' => $pending->id]), 'reason'))->toBe('not_finished')
        ->and($hooks->operation('webhooks.redeliver', ['id' => '019a8b7c-0000-7000-8000-000000000001'])->getStatusCode())->toBe(404);
});

it('waits for a debounced delivery only where the response is finished', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 10]);
    $hooks->news();
    $created = $hooks->deliveryIds();
    $sender = $hooks->container()->webhookSender();
    $waited = [];
    $sleep = static function (int $seconds) use (&$waited, $hooks): void {
        $waited[] = $seconds;
        $hooks->clock->advance("PT{$seconds}S");
    };

    $sender->afterResponse($created, false, $sleep);

    expect($waited)->toBe([])
        ->and($hooks->transport->requests)->toBe([])
        ->and($sender->secondsUntilDue($created))->toBe(10);

    $sender->afterResponse($created, true, $sleep);

    expect($waited)->toBe([10])
        ->and($hooks->transport->requests)->toHaveCount(1)
        ->and($sender->secondsUntilDue($created))->toBe(0);
});

it('keeps header values only for the address they were saved for', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'headers' => [['name' => 'Authorization', 'value' => 'Bearer one']]]);
    $another = 'https://hooks.example.com/another';
    $test = static function () use ($hooks, $id): array {
        $hooks->operation('webhooks.test', ['id' => $id], terminate: true);

        return end($hooks->transport->requests) ?: throw new LogicException('No test was sent.');
    };

    $refused = $hooks->operation('webhooks.update', ['id' => $id, 'url' => $another]);

    expect($refused->getStatusCode())->toBe(422)
        ->and(json($refused, 'errors'))->toBe(['headers' => 'required'])
        // A refusal leaves the webhook as it was, at its address with its headers.
        ->and($test())->toMatchArray(['url' => 'https://hooks.example.com/build'])
        ->and($test()['headers']['Authorization'] ?? null)->toBe('Bearer one')
        // The same address again changes nothing, so nothing is asked for.
        ->and($hooks->operation('webhooks.update', ['id' => $id, 'url' => 'https://hooks.example.com/build'])->getStatusCode())->toBe(200);

    $hooks->operation('webhooks.update', ['id' => $id, 'url' => $another, 'headers' => [['name' => 'Authorization', 'value' => 'Bearer two']]]);

    expect($test())->toMatchArray(['url' => $another])
        ->and($test()['headers']['Authorization'] ?? null)->toBe('Bearer two')
        ->and(json($hooks->operation('webhooks.update', ['id' => $id, 'url' => 'https://hooks.example.com/third', 'headers' => []]), 'webhook'))
        ->toMatchArray(['headers' => [], 'secret' => true]);
});

it('updates and deletes webhooks with their deliveries', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook(['secret' => 'a-very-long-signing-secret', 'headers' => [['name' => 'X-Key', 'value' => 'one']]]);

    $updated = $hooks->operation('webhooks.update', ['id' => $id, 'name' => 'Deploy', 'secret' => null]);

    expect(json($updated, 'webhook'))->toMatchArray(['name' => 'Deploy', 'secret' => false, 'headers' => ['X-Key'], 'url' => 'https://hooks.example.com/…']);

    $hooks->operation('webhooks.test', ['id' => $id]);

    expect($hooks->operation('webhooks.delete', ['id' => $id])->getStatusCode())->toBe(200)
        ->and($hooks->deliveries())->toBe([])
        ->and($hooks->operation('webhooks.update', ['id' => $id, 'name' => 'Gone'])->getStatusCode())->toBe(404);
});

it('keeps the latest deliveries of each webhook', function (): void {
    $hooks = WebhookHarness::create();
    $id = $hooks->webhook();

    for ($index = 0; $index < 55; $index++) {
        $hooks->operation('webhooks.test', ['id' => $id]);
        $hooks->deliver();
    }

    expect(json($hooks->operation('webhooks.deliveries', ['webhookId' => $id, 'limit' => 100]), 'deliveries'))->toHaveCount(DeliveryRepository::KEEP);
});

it('queues another delivery when the one gathering events was claimed meanwhile', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 10]);
    $hooks->news('Un');
    $draft = $hooks->news('Dos', publish: false);
    $container = $hooks->container();
    $connection = $container->connection();
    $table = $connection->table('webhook_deliveries');
    // Another request claims the delivery between reading it and adding to it.
    $connection->execute("CREATE TEMP TRIGGER claim_first BEFORE UPDATE OF events ON {$table}"
        . " BEGIN UPDATE {$table} SET status = 'sending' WHERE id = OLD.id; SELECT RAISE(IGNORE); END");
    $record = $container->records()->find($draft);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($hooks->content->newsModel);
    assert($record !== null && $model !== null);
    $container->records()->publish($record, $model, $schema, 'someone');

    $rows = $container->connection()->fetchAll("SELECT status, events FROM {$table} ORDER BY id");

    expect(array_column($rows, 'status'))->toBe(['sending', 'pending'])
        ->and($rows[1]['events'] ?? '')->toContain($record->id);
});

it('counts a claim that ran out as an attempt, and stops at the last one', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 0]);
    $hooks->news();
    $connection = $hooks->container()->connection();
    $table = $connection->table('webhook_deliveries');
    // Its requests died while sending, five times, the last lease run out.
    $connection->execute("UPDATE {$table} SET status = 'sending', attempts = 5, lease_until = '2000-01-01 00:00:00'");

    expect($hooks->deliver())->toBe(1)
        ->and($hooks->transport->requests)->toBe([])
        ->and($hooks->deliveries()[0])->toMatchArray(['status' => 'failed', 'attempts' => 6, 'error' => 'lease_expired']);
});

it('keeps the work after a response within its time budget', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 30]);
    $hooks->news();
    $sender = $hooks->container()->webhookSender();
    $waited = [];

    // A debounce longer than the budget allows is left to a later request.
    $sender->afterResponse($hooks->deliveryIds(), true, static function (int $seconds) use (&$waited): void {
        $waited[] = $seconds;
    });

    expect($waited)->toBe([])
        ->and($hooks->transport->requests)->toBe([]);

    $hooks->clock->advance('PT30S');

    // No attempt starts that could end after the deadline.
    expect($sender->deliverDue(5, 10, $hooks->clock->now()->getTimestamp() + 5))->toBe(0)
        ->and($sender->deliverDue(5, 10, $hooks->clock->now()->getTimestamp() + 10))->toBe(1);
});

it('sends after admin requests only, never after a site reads the Content API', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 0]);
    $hooks->news();
    $application = new Application($hooks->container());
    $read = Request::create('/api/content/category');
    $application->handle($read);
    $application->terminate($read);

    expect($hooks->transport->requests)->toBe([]);

    $hooks->operation('webhooks.list', terminate: true);

    expect($hooks->transport->requests)->toHaveCount(1);
});

it('calls build hooks when a conversion rewrites published records', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['record.rewritten'], 'debounceSeconds' => 0]);
    $draft = $hooks->news('Esborrany', publish: false);
    $published = $hooks->news('Publicat');
    $container = $hooks->container();
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($hooks->content->newsModel);
    assert($model !== null);

    foreach ([$draft, $published] as $id) {
        $record = $container->records()->find($id);
        assert($record !== null);
        $container->records()->rewrite($record, $model, $schema, $record->draft, $record->published);
    }

    $hooks->deliver();

    expect($hooks->sentEvents())->toHaveCount(1)
        ->and($hooks->sentEvents()[0] ?? [])->toMatchArray(['event' => 'record.rewritten', 'record' => ['id' => $published, 'model' => 'news', 'locales' => null]]);
});

it('tells webhooks of a published record moved in a manual order, once per move', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['record.moved'], 'debounceSeconds' => 0]);
    $first = $hooks->news('Primer');
    $second = $hooks->news('Segon');
    $draft = $hooks->news('Esborrany', publish: false);
    $hooks->operation('models.update', ['id' => $hooks->content->newsModel, 'defaultOrder' => ['by' => 'manual']]);
    $move = static fn(string $id, ?string $after): int => $hooks->operation('records.move', ['id' => $id, 'after' => $after])->getStatusCode();

    // A draft is not on the site, so its place there does not change.
    expect($move($draft, null))->toBe(200)
        ->and($hooks->deliver())->toBe(0);

    // Each move halves a gap until the records are numbered again: still one event per move.
    foreach (range(1, 14) as $index) {
        expect($move($index % 2 === 1 ? $first : $second, $draft))->toBe(200);
    }

    $hooks->deliver();
    $events = array_merge(...array_map($hooks->sentEvents(...), array_keys($hooks->transport->requests)));

    expect($events)->toHaveCount(14)
        ->and($events[0] ?? [])->toMatchArray(['event' => 'record.moved', 'record' => ['id' => $first, 'model' => 'news', 'locales' => null]])
        ->and(array_column($events, 'event'))->each->toBe('record.moved');
});

it('tells webhooks of a move that renumbering leaves at the same number', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['record.moved'], 'debounceSeconds' => 0]);
    $ids = ['a' => $hooks->news('A'), 'b' => $hooks->news('B'), 'r' => $hooks->news('R')];
    $hooks->operation('models.update', ['id' => $hooks->content->newsModel, 'defaultOrder' => ['by' => 'manual']]);
    $connection = $hooks->container()->connection();

    // No whole number between A and B: moving R after A numbers them again, and R keeps 2048.
    foreach (['a' => 1500, 'b' => 1501, 'r' => 2048] as $key => $position) {
        $connection->execute('UPDATE ' . $connection->table('records') . ' SET position = :position WHERE id = :id', ['position' => $position, 'id' => $ids[$key]]);
    }

    expect($hooks->operation('records.move', ['id' => $ids['r'], 'after' => $ids['a']])->getStatusCode())->toBe(200);

    $hooks->deliver();
    $events = array_merge(...array_map($hooks->sentEvents(...), array_keys($hooks->transport->requests)));
    $positions = array_column($connection->fetchAll('SELECT id, position FROM ' . $connection->table('records') . ' ORDER BY position'), 'position', 'id');

    expect(array_keys($positions))->toBe([$ids['a'], $ids['r'], $ids['b']])
        ->and($positions[$ids['r']] ?? null)->toEqual(2048)
        ->and($events)->toHaveCount(1)
        ->and($events[0] ?? [])->toMatchArray(['event' => 'record.moved', 'record' => ['id' => $ids['r'], 'model' => 'news', 'locales' => null]]);
});

it('changes nothing for a move that leaves the record where it is', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['record.moved'], 'debounceSeconds' => 0]);
    $first = $hooks->news('Primer');
    $second = $hooks->news('Segon');
    $hooks->operation('models.update', ['id' => $hooks->content->newsModel, 'defaultOrder' => ['by' => 'manual']]);
    $connection = $hooks->container()->connection();
    $state = static fn(): array => [
        $connection->fetchAll('SELECT id, position FROM ' . $connection->table('records') . ' ORDER BY id'),
        $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('content_changes')),
    ];
    $before = $state();
    // The list shows the last changed first when switching: Segon, then Primer.
    $moves = [['id' => $first, 'after' => $second], ['id' => $second, 'after' => null]];

    foreach ($moves as $move) {
        $response = $hooks->operation('records.move', $move);

        expect($response->getStatusCode())->toBe(200)
            ->and(body($response))->toBe($move);
    }

    expect($state())->toBe($before)
        ->and($hooks->deliveries())->toBe([]);
});

it('queues a move in its transaction', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['events' => ['record.moved'], 'debounceSeconds' => 0]);
    $first = $hooks->news('Primer');
    $hooks->news('Segon');
    $hooks->operation('models.update', ['id' => $hooks->content->newsModel, 'defaultOrder' => ['by' => 'manual']]);
    $container = $hooks->container();
    $record = $container->records()->find($first);
    $model = $container->schemaFiles()->load()->model($hooks->content->newsModel);
    assert($record !== null && $model !== null);

    try {
        $container->connection()->transaction(static function () use ($container, $record, $model): void {
            $container->records()->move($record, $model, null);

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
    }

    expect($hooks->deliveries())->toBe([]);

    $container->connection()->transaction(static fn() => $container->records()->move($record, $model, null));

    expect($hooks->deliveries())->toHaveCount(1);
});

it('counts the events of a long burst instead of starting more deliveries', function (): void {
    $hooks = WebhookHarness::create();
    $hooks->webhook(['debounceSeconds' => 10]);
    $id = $hooks->news(publish: false);
    $container = $hooks->container();
    $record = $container->records()->find($id);
    $model = $container->schemaFiles()->load()->model($hooks->content->newsModel);
    assert($record !== null && $model !== null);

    for ($index = 0; $index < WebhookQueue::MAX_EVENTS + 5; $index++) {
        $container->webhookQueue()->recordChanged(new RecordChange(RecordChangeKind::Published, $record, $model, true));
    }

    $hooks->clock->advance('PT10S');
    $hooks->deliver();
    $events = $hooks->sentEvents();

    expect($hooks->transport->requests)->toHaveCount(1)
        ->and($events)->toHaveCount(WebhookQueue::MAX_EVENTS + 1)
        ->and($events[WebhookQueue::MAX_EVENTS] ?? null)->toBe(['event' => 'events.omitted', 'count' => 5])
        ->and($hooks->deliveries()[0])->toMatchArray(['eventCount' => WebhookQueue::MAX_EVENTS + 5, 'events' => ['record.published']])
        ->and($hooks->transport->requests[0]['headers']['X-Croon-Event'] ?? null)->toBe('record.published');
});
