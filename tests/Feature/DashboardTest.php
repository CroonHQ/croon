<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Content\ActorNames;
use Croon\Content\ContentSummary;
use Croon\Content\RecordPresenter;
use Croon\Schema\Schema;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\FakePro;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

it('summarizes records by model, the latest edits, and the last weeks', function (): void {
    $fixture = ContentFixture::create();
    $tech = $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    $fixture->record($fixture->categoryModel, ['name' => 'Draft'], publish: false);
    $news = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $news, 'version' => versionOf($fixture->paths, $news), 'values' => ['price' => 4]]);
    $home = $fixture->record($fixture->pageModel, ['heading' => ['ca' => 'Inici']]);
    $block = json(operation($fixture->paths, $fixture->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $dashboard = operation($fixture->paths, $fixture->session, 'dashboard.get');
    $weeks = (array) json($dashboard, 'weeks');
    $thisWeek = is_array(end($weeks)) ? end($weeks) : [];

    expect($dashboard->getStatusCode())->toBe(200)
        ->and(array_column((array) json($dashboard, 'models'), 'apiKey'))->toBe(['category', 'home', 'news'])
        ->and(in_array($block, array_column((array) json($dashboard, 'models'), 'id'), true))->toBeFalse()
        ->and(json($dashboard, 'models.0.records'))->toBe(['total' => 2, 'draft' => 1, 'published' => 1, 'changed' => 0])
        ->and(json($dashboard, 'models.2.records'))->toBe(['total' => 1, 'draft' => 0, 'published' => 0, 'changed' => 1])
        ->and(json($dashboard, 'models.1.record'))->toBe(['id' => $home, 'status' => 'published'])
        ->and(json($dashboard, 'models.0.record'))->toBeNull()
        ->and(json($dashboard, 'recent.0.record.id'))->toBe($home)
        ->and(json($dashboard, 'recent.0.updatedBy'))->toBe(['type' => 'user', 'name' => 'Test Admin'])
        ->and(array_column(array_column((array) json($dashboard, 'recent'), 'record'), 'id'))->toContain($tech)
        ->and(count($weeks))->toBe(12)
        ->and($thisWeek)->toMatchArray(['created' => 4, 'published' => 3]);
});

it('counts a record published again with fields in another order as published', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'price' => 2]);
    $connection = (new Container($fixture->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . ' SET published = :reordered WHERE id = :id', [
        'reordered' => json_encode([$fixture->fields['price'] => 2, $fixture->fields['title'] => ['ca' => 'Hola', 'en' => 'Hola']], JSON_THROW_ON_ERROR),
        'id' => $record,
    ]);

    expect(json(operation($fixture->paths, $fixture->session, 'dashboard.get'), 'models.2.records'))
        ->toBe(['total' => 1, 'draft' => 0, 'published' => 1, 'changed' => 0]);
});

it('shows the dashboard to every role that reads content, and to nobody else', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    createUser($fixture->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($fixture->paths, 'grace@example.com');
    $secret = json(operation($fixture->paths, $fixture->session, 'tokens.create', ['name' => 'Reader', 'role' => 'editor', 'readOnly' => true]), 'secret');

    expect(json(operation($fixture->paths, $editor, 'dashboard.get'), 'models.0.records.total'))->toBe(1)
        ->and(operation($fixture->paths, is_string($secret) ? $secret : '', 'dashboard.get')->getStatusCode())->toBe(200)
        ->and(request('POST', '/api/admin/dashboard.get', $fixture->paths->root, json: '{}')->getStatusCode())->toBe(401);
});

it('gives the version of a loaded Pro to the signed in, never to the public health check', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $without = json(operation($paths, $session, 'dashboard.get'), 'pro');
    // A version Croon itself never has, so the health check cannot hold it by chance.
    FakePro::install($paths, ['version' => '7.3.1']);
    $health = (string) request('GET', '/api/health', $paths->root)->getContent();

    expect($without)->toBeNull()
        ->and(json(operation($paths, $session, 'dashboard.get'), 'pro'))->toBe('7.3.1')
        ->and(str_contains($health, '7.3.1') || str_contains($health, 'pro'))->toBeFalse();
});

it('leaves out a Pro that did not load', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    FakePro::install($paths, trusted: false);

    expect(json(operation($paths, signIn($paths), 'dashboard.get'), 'pro'))->toBeNull();
});

it('names who last edited a record only while they exist', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    $connection = (new Container($fixture->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . " SET updated_by = 'gone' WHERE id = :id", ['id' => $record]);

    expect(json(operation($fixture->paths, $fixture->session, 'dashboard.get'), 'recent.0.updatedBy'))->toBeNull();
});

it('names API tokens that edited records only to those who manage tokens', function (): void {
    $fixture = ContentFixture::create();
    $secret = json(operation($fixture->paths, $fixture->session, 'tokens.create', ['name' => 'Importer', 'role' => 'editor', 'readOnly' => false]), 'secret');
    $token = is_string($secret) ? $secret : throw new LogicException('No token.');
    operation($fixture->paths, $token, 'records.create', ['modelId' => $fixture->categoryModel, 'values' => ['name' => 'Imported']]);
    createUser($fixture->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($fixture->paths, 'grace@example.com');

    expect(json(operation($fixture->paths, $fixture->session, 'dashboard.get'), 'recent.0.updatedBy'))->toBe(['type' => 'token', 'name' => 'Importer'])
        ->and(json(operation($fixture->paths, $editor, 'dashboard.get'), 'recent.0.updatedBy'))->toBe(['type' => 'token', 'name' => null]);
});

it('counts the last 12 weeks from Monday to Sunday in UTC', function (): void {
    $fixture = ContentFixture::create();
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($fixture->categoryModel) ?? throw new LogicException('No model.');
    $connection = $container->connection();
    $at = static function (string $created, ?string $published = null) use ($container, $connection, $model, $schema): void {
        $record = $container->records()->create($model, $schema, [], null, 'test');
        $connection->execute('UPDATE ' . $connection->table('records') . ' SET created_at = :created, published_at = :published WHERE id = :id', ['created' => $created, 'published' => $published, 'id' => $record->id]);
    };

    $at('2026-08-23 23:59:59');
    $at('2026-08-24 00:00:00');
    $at('2026-11-15 23:59:59', '2026-11-15 23:59:59');
    $at('2026-11-16 00:00:00');
    $summary = new ContentSummary($connection, $container->records(), new ActorNames($connection), new RecordPresenter($container->schemaReader()->types()));
    $sunday = $summary->summarize([$model], new Schema([$model]), new DateTimeImmutable('2026-11-15 23:59:59 UTC'), false)['weeks'];
    $monday = $summary->summarize([$model], new Schema([$model]), new DateTimeImmutable('2026-11-16 00:00:00 UTC'), false)['weeks'];

    expect(count($sunday))->toBe(12)
        ->and($sunday[0])->toBe(['start' => '2026-08-24', 'created' => 1, 'published' => 0])
        ->and($sunday[11])->toBe(['start' => '2026-11-09', 'created' => 1, 'published' => 1])
        ->and(array_sum(array_column($sunday, 'created')))->toBe(2)
        ->and($monday[0])->toBe(['start' => '2026-08-31', 'created' => 0, 'published' => 0])
        ->and($monday[10])->toBe(['start' => '2026-11-09', 'created' => 1, 'published' => 1])
        ->and($monday[11])->toBe(['start' => '2026-11-16', 'created' => 1, 'published' => 0]);
});
