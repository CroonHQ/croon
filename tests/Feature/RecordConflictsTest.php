<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Extension\RecordHolder;
use Croon\Operations\OperationConflict;
use Croon\Schema\Field;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\HeldRecordsPackage;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls `$name` as the fixture's administrator.
 *
 * @param  array<mixed>  $input
 */
function conflictCall(ContentFixture $content, string $name, array $input): Response
{
    return operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
}

it('raises the version each time the draft changes, and only then', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $save = static fn(int $version, array $values): Response => operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => $version, 'values' => $values]);

    expect(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.meta.version'))->toBe(1)
        ->and(json($save(1, ['price' => 3]), 'record.meta.version'))->toBe(2)
        ->and(json($save(2, ['price' => 3]), 'record.meta.version'))->toBe(2)
        ->and(json(operation($content->paths, $content->session, 'records.publish', ['id' => $id]), 'record.meta.version'))->toBe(2)
        ->and(json(operation($content->paths, $content->session, 'records.removeLocale', ['id' => $id, 'version' => 2, 'locale' => 'en']), 'record.meta.version'))->toBe(3);
});

it('refuses a change made from an older draft, naming who changed it since', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => 1, 'values' => ['price' => 3]]);

    $stale = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => 1, 'values' => ['price' => 5]]);

    expect($stale->getStatusCode())->toBe(409)
        ->and(json($stale, 'reason'))->toBe('changed')
        ->and(json($stale, 'version'))->toBe(2)
        ->and(json($stale, 'updatedBy'))->toBe(['type' => 'user', 'name' => 'Test Admin'])
        ->and(json($stale, 'updatedAt'))->toBeString()
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.draft.price'))->toBe(3)
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => 2, 'values' => ['price' => 5]]), 'record.draft.price'))->toBe(5);
});

it('never writes a draft read before another request saved it', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    $container = new Container($content->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No model.');
    $read = $container->records()->find($id) ?? throw new LogicException('No record.');
    $container->records()->saveDraft($read, $model, $schema, [...$read->draft, 'price' => 5], null, 'other');

    $unchanged = $container->records()->saveDraft($read, $model, $schema, $read->draft, null, 'test');

    expect($unchanged->version)->toBe(2)
        ->and($unchanged->draft['price'] ?? null)->toBe(5)
        ->and(fn() => $container->records()->saveDraft($read, $model, $schema, [...$read->draft, 'price' => 7], null, 'test'))
        ->toThrow(OperationConflict::class)
        ->and(versionOf($content->paths, $id))->toBe(2);
});

it('asks for the version of every change to a draft, and checks it where it is optional', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'body' => 'Un text llarg'], publish: false);
    $call = static fn(string $name, array $input): Response => conflictCall($content, $name, $input);
    $revision = jsonText($call('records.revisions', ['id' => $id]), 'revisions.0.id');

    expect(json($call('records.update', ['id' => $id, 'values' => ['price' => 3]]), 'errors'))->toBe(['version' => 'required'])
        ->and(json($call('records.update', ['id' => $id, 'version' => 0, 'values' => ['price' => 3]]), 'errors'))->toBe(['version' => 'invalid'])
        ->and(json($call('records.addLocale', ['id' => $id, 'locale' => 'en']), 'errors'))->toBe(['version' => 'required'])
        ->and(json($call('records.removeLocale', ['id' => $id, 'locale' => 'ca']), 'errors'))->toBe(['version' => 'required'])
        ->and(json($call('records.restoreRevision', ['id' => $revision]), 'errors'))->toBe(['version' => 'required'])
        ->and(json($call('records.patch', ['id' => $id, 'version' => 7, 'edits' => [['field' => 'body', 'find' => 'llarg', 'replace' => 'curt']]]), 'reason'))->toBe('changed')
        ->and(json($call('records.patch', ['id' => $id, 'edits' => [['field' => 'body', 'find' => 'llarg', 'replace' => 'curt']]]), 'record.meta.version'))->toBe(2)
        ->and(json($call('records.delete', ['id' => $id, 'version' => 1]), 'reason'))->toBe('changed')
        ->and(json($call('records.delete', ['id' => $id, 'version' => 2]), 'deleted'))->toBe($id);
});

it('refuses changes to a record someone else holds, naming them, but lets its holder save and anyone publish', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'body' => 'Un text'], publish: false);
    $grace = createUser($content->paths, Role::Editor, 'grace@example.com');
    testPackages([new HeldRecordsPackage(new RecordHolder($grace->id, $grace->name))]);
    $holder = signIn($content->paths, 'grace@example.com');
    $call = static fn(string $name, array $input): Response => conflictCall($content, $name, $input);

    foreach ([
        $call('records.update', ['id' => $id, 'version' => 1, 'values' => ['price' => 3]]),
        $call('records.patch', ['id' => $id, 'edits' => [['field' => 'body', 'find' => 'text', 'replace' => 'altre text']]]),
        $call('records.removeLocale', ['id' => $id, 'version' => 1, 'locale' => 'ca']),
        $call('records.delete', ['id' => $id]),
    ] as $refused) {
        expect($refused->getStatusCode())->toBe(409)
            ->and(json($refused, 'reason'))->toBe('locked')
            ->and(json($refused, 'holder'))->toBe(['id' => $grace->id, 'name' => $grace->name]);
    }

    expect(json($call('records.publish', ['id' => $id]), 'record.status'))->toBe('published')
        ->and(json(operation($content->paths, $holder, 'records.update', ['id' => $id, 'version' => 1, 'values' => ['price' => 3]]), 'record.draft.price'))->toBe(3);
});

/**
 * The text the index holds for the record's `title` in `$version` and `$locale`.
 */
function indexedTitle(Container $container, string $id, string $fieldId, string $version, string $locale): ?string
{
    $value = $container->connection()->fetchValue(
        'SELECT text_value FROM ' . $container->connection()->table('record_values') . ' WHERE record_id = :id AND version = :version AND field_id = :field AND locale = :locale',
        ['id' => $id, 'version' => $version, 'field' => $fieldId, 'locale' => $locale],
    );

    return is_string($value) ? $value : null;
}

it('publishes only the draft it read, so the site, its filters, and the index show one revision', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $container = new Container($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No news model.');
    $title = array_values(array_filter($model->fields, static fn(Field $field): bool => $field->apiKey === 'title'))[0] ?? throw new LogicException('No title field.');
    $records = $container->records();
    // A publication checks the draft it read; another request saves a new one before it writes.
    $read = $records->find($id) ?? throw new LogicException('No record.');
    $records->saveDraft($read, $model, $schema, [$title->id => ['ca' => 'Adéu', 'en' => 'Bye']], null, 'someone');

    expect(fn() => $records->publish($read, $model, $schema, 'someone'))->toThrow(OperationConflict::class)
        ->and($records->find($id)->published)->toBeNull()
        ->and(indexedTitle($container, $id, $title->id, 'published', 'ca'))->toBeNull();

    $current = $records->find($id);
    $records->publish($current, $model, $schema, 'someone');

    expect($records->find($id)?->published[$title->id] ?? null)->toBe(['ca' => 'Adéu', 'en' => 'Bye'])
        ->and(indexedTitle($container, $id, $title->id, 'published', 'ca'))->toBe(indexedTitle($container, $id, $title->id, 'draft', 'ca'));
});

it('refuses a draft read before the record was published or unpublished, whose index would be stale', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $container = new Container($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No news model.');
    $title = array_values(array_filter($model->fields, static fn(Field $field): bool => $field->apiKey === 'title'))[0] ?? throw new LogicException('No title field.');
    $records = $container->records();
    $read = $records->find($id) ?? throw new LogicException('No record.');
    $published = $records->publish($read, $model, $schema, 'someone');

    expect(fn() => $records->saveDraft($read, $model, $schema, [$title->id => ['ca' => 'Adéu', 'en' => 'Bye']], null, 'someone'))->toThrow(OperationConflict::class)
        ->and(indexedTitle($container, $id, $title->id, 'published', 'ca'))->toBeString();

    $records->unpublish($published, $model, $schema, 'someone');

    expect(fn() => $records->saveDraft($published, $model, $schema, [$title->id => ['ca' => 'Adéu', 'en' => 'Bye']], null, 'someone'))->toThrow(OperationConflict::class)
        ->and(indexedTitle($container, $id, $title->id, 'published', 'ca'))->toBeNull();
});

it('refuses to unpublish from a draft another request changed since', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: true);
    $container = new Container($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No news model.');
    $title = array_values(array_filter($model->fields, static fn(Field $field): bool => $field->apiKey === 'title'))[0] ?? throw new LogicException('No title field.');
    $records = $container->records();
    $read = $records->find($id) ?? throw new LogicException('No record.');
    $records->saveDraft($read, $model, $schema, [$title->id => ['ca' => 'Adéu', 'en' => 'Bye']], null, 'someone');

    expect(fn() => $records->unpublish($read, $model, $schema, 'someone'))->toThrow(OperationConflict::class)
        ->and($records->find($id)->published)->toBeArray()
        ->and(indexedTitle($container, $id, $title->id, 'draft', 'ca') === indexedTitle($container, $id, $title->id, 'published', 'ca'))->toBeFalse();
});
