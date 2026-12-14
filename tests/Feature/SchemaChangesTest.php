<?php

declare(strict_types=1);

use Croon\Config\SchemaEditing;
use Croon\Paths;
use Croon\Schema\Field;
use Croon\Schema\Locale;
use Croon\Schema\LocaleStatus;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installed temporary installation with a signed-in developer and a
 * News model with a title, made through the API.
 *
 * @return array{0: Paths, 1: string}
 */
function changesInstallation(SchemaEditing $editing = SchemaEditing::Open): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $session = signIn($paths);
    $news = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']), 'model.id');
    operation($paths, $session, 'fields.create', ['modelId' => $news, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);

    if ($editing === SchemaEditing::Locked) {
        $config = $paths->root . '/config.php';
        file_put_contents($config, str_replace("'open'", "'locked'", (string) file_get_contents($config)));
    }

    return [$paths, $session];
}

/**
 * Edits a schema file as a pull or an upload would.
 */
function editSchemaFile(Paths $paths, string $file, string $search, string $replace): void
{
    $path = $paths->schema($file);
    file_put_contents($path, str_replace($search, $replace, (string) file_get_contents($path)));
}

function forgetSnapshot(Paths $paths): void
{
    $connection = testContainer($paths)->connection();
    $connection->execute('DELETE FROM ' . $connection->table('schema_snapshot'));
}

it('keeps a snapshot of the files each change applies', function (): void {
    [$paths, $session] = changesInstallation();
    $container = testContainer($paths);

    expect($container->schemaState()->appliedFiles())->toBe($container->schemaFiles()->read())
        ->and(json(operation($paths, $session, 'schema.changes'), 'changes'))->toBe([])
        ->and(json(operation($paths, $session, 'schema.changes'), 'baseline'))->toBe('known')
        ->and(json(operation($paths, $session, 'schema.changes'), 'inSync'))->toBeTrue();
});

it('lists what the files changed outside the panel', function (): void {
    [$paths, $session] = changesInstallation();
    editSchemaFile($paths, 'models/news.json', '"label": "News"', '"label": "Latest news"');
    editSchemaFile($paths, 'models/news.json', '"required": false', '"required": true');

    $response = operation($paths, $session, 'schema.changes');
    $status = operation($paths, $session, 'schema.status');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'valid'))->toBeTrue()
        ->and(json($response, 'inSync'))->toBeFalse()
        ->and(json($response, 'hash'))->toBe(json($status, 'hash'))
        ->and(json($response, 'appliedHash'))->toBe(json($status, 'appliedHash'))
        ->and(json($response, 'changes.0.kind'))->toBe('model.changed')
        ->and(json($response, 'changes.0.model.label'))->toBe('Latest news')
        ->and(json($response, 'changes.0.details'))->toBe([['property' => 'label', 'from' => 'News', 'to' => 'Latest news']])
        ->and(json($response, 'changes.1.kind'))->toBe('field.changed')
        ->and(json($response, 'changes.1.field.apiKey'))->toBe('title')
        ->and(json($response, 'changes.1.touchesData'))->toBeTrue()
        ->and(json($response, 'changes.2'))->toBeNull();
});

it('refuses every schema edit while outside changes are pending, so none undoes them', function (): void {
    [$paths, $session] = changesInstallation();
    editSchemaFile($paths, 'models/news.json', '"label": "News"', '"label": "Latest news"');
    $news = json(operation($paths, $session, 'schema.changes'), 'changes.0.model.id');

    $created = operation($paths, $session, 'models.create', ['apiKey' => 'page', 'kind' => 'collection', 'label' => 'Pages']);
    $updated = operation($paths, $session, 'models.update', ['id' => $news, 'description' => 'Daily']);
    $locales = operation($paths, $session, 'locales.update', ['locales' => [['code' => 'en', 'name' => 'English', 'status' => 'public']]]);

    expect($created->getStatusCode())->toBe(409)
        ->and(json($created, 'reason'))->toBe('changes_pending')
        ->and(json($updated, 'reason'))->toBe('changes_pending')
        ->and(json($locales, 'reason'))->toBe('changes_pending')
        ->and(editSchemaFileText($paths, 'models/news.json'))->toContain('"label": "Latest news"')
        ->and(array_column((array) json(operation($paths, $session, 'schema.changes'), 'changes'), 'kind'))->toBe(['model.changed']);
});

it('records an edit made while in sync as applied', function (): void {
    [$paths, $session] = changesInstallation();
    operation($paths, $session, 'models.create', ['apiKey' => 'page', 'kind' => 'collection', 'label' => 'Pages']);

    expect(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($paths, $session, 'schema.changes'), 'changes'))->toBe([]);
});

/**
 * The text of a schema file.
 */
function editSchemaFileText(Paths $paths, string $file): string
{
    return (string) file_get_contents($paths->schema($file));
}

it('takes the snapshot of an older installation whose files match what it applied', function (): void {
    [$paths, $session] = changesInstallation();
    forgetSnapshot($paths);

    expect(json(operation($paths, $session, 'schema.changes'), 'baseline'))->toBe('known')
        ->and(testContainer($paths)->schemaState()->appliedFiles())->toBe(testContainer($paths)->schemaFiles()->read());

    editSchemaFile($paths, 'models/news.json', '"label": "News"', '"label": "Latest news"');

    expect(json(operation($paths, $session, 'schema.changes'), 'changes.0.kind'))->toBe('model.changed');
});

it('compares an installation that applied nothing with a schema without models', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $response = operation($paths, signIn($paths), 'schema.changes');

    expect(json($response, 'baseline'))->toBe('known')
        ->and(json($response, 'inSync'))->toBeTrue()
        ->and(json($response, 'appliedHash'))->toBeNull()
        ->and(json($response, 'changes'))->toBe([]);
});

it('lists the models of files uploaded before anything was applied as added', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $schema = new Schema(
        [new Model('m_news00000000', 'news', ModelKind::Collection, 'News', ''), new Model('m_hero00000000', 'hero', ModelKind::Block, 'Hero', '')],
        [new Locale('ca', 'Català'), new Locale('en', 'English')],
    );
    testContainer($paths)->schemaFiles()->save(new Schema(), $schema);

    $response = operation($paths, signIn($paths), 'schema.changes');

    expect(json($response, 'baseline'))->toBe('known')
        ->and(json($response, 'inSync'))->toBeFalse()
        ->and(array_column((array) json($response, 'changes'), 'kind'))->toBe(['model.added', 'model.added'])
        ->and(json($response, 'changes.0.model.apiKey'))->toBe('news')
        ->and(json($response, 'changes.1.model.apiKey'))->toBe('hero');
});

it('describes each change well enough to put it in words', function (): void {
    [$paths, $session] = changesInstallation();
    $files = testContainer($paths)->schemaFiles();
    $applied = $files->load();
    $events = new Model('m_events000000', 'events', ModelKind::Collection, 'Events', '', [
        new Field('f_name00000000', 'name', 'text', 'Name', false, false, null, [], [], new Presentation('', '', 'input')),
        new Field('f_notes0000000', 'notes', 'longText', 'Notes', false, false, null, ['format' => 'markdown'], [], new Presentation('', '', 'markdown')),
    ], publicRead: true);
    $files->save($applied, new Schema(
        [...$applied->models(), $events],
        [...$applied->locales, new Locale('fr', 'Français', LocaleStatus::Hidden)],
    ));

    $response = operation($paths, $session, 'schema.changes');
    $kinds = array_column((array) json($response, 'changes'), 'kind');
    $model = array_search('model.added', $kinds, true);
    $locale = array_search('locale.added', $kinds, true);

    expect(array_keys($kinds, 'model.added', true))->toHaveCount(1)
        ->and(json($response, "changes.{$model}.model.apiKey"))->toBe('events')
        ->and(json($response, "changes.{$model}.model.publicRead"))->toBeTrue()
        ->and(array_column((array) json($response, "changes.{$model}.model.fields"), 'type', 'apiKey'))->toBe(['name' => 'text', 'notes' => 'longText'])
        ->and(json($response, "changes.{$model}.model.fields.1.settings.format"))->toBe('markdown')
        ->and(json($response, "changes.{$locale}.locale"))->toBe(['code' => 'fr', 'name' => 'Français', 'status' => 'hidden']);
});

it('names a changed field with its settings, and lists the fields of added models only', function (): void {
    [$paths, $session] = changesInstallation();
    editSchemaFile($paths, 'models/news.json', '"label": "Title"', '"label": "Headline"');

    $response = operation($paths, $session, 'schema.changes');

    expect(json($response, 'changes.0.field'))->toMatchArray(['apiKey' => 'title', 'type' => 'text', 'settings' => []])
        ->and(json($response, 'changes.0.details'))->toBe([['property' => 'label', 'from' => 'Title', 'to' => 'Headline']])
        ->and(json($response, 'changes.0.model'))->not->toHaveKey('fields');
});

it('treats a snapshot of another hash as none, as after restoring an older dump', function (): void {
    [$paths, $session] = changesInstallation();
    $container = testContainer($paths);
    $connection = $container->connection();
    $connection->execute('UPDATE ' . $connection->table('schema_snapshot') . " SET hash = 'older'");

    expect($container->schemaState()->appliedFiles())->toBeNull()
        ->and(json(operation($paths, $session, 'schema.changes'), 'baseline'))->toBe('known')
        ->and($container->schemaState()->appliedFiles())->toBe($container->schemaFiles()->read());
});

it('says the baseline is unknown when an older installation already has changes pending', function (): void {
    [$paths, $session] = changesInstallation();
    forgetSnapshot($paths);
    editSchemaFile($paths, 'models/news.json', '"label": "News"', '"label": "Latest news"');

    $response = operation($paths, $session, 'schema.changes');

    expect(json($response, 'baseline'))->toBe('unknown')
        ->and(json($response, 'inSync'))->toBeFalse()
        ->and(json($response, 'changes'))->toBe([])
        ->and(testContainer($paths)->schemaState()->appliedFiles())->toBeNull();
});

it('lists no changes while the files are invalid', function (): void {
    [$paths, $session] = changesInstallation();
    file_put_contents($paths->schema('models/broken.json'), '{');

    $response = operation($paths, $session, 'schema.changes');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'valid'))->toBeFalse()
        ->and(json($response, 'errors'))->toBe(['models/broken.json' => 'invalid_json'])
        ->and(json($response, 'errorLines'))->toBe([])
        ->and(json($response, 'hash'))->toBeNull()
        ->and(json($response, 'changes'))->toBe([]);
});

it('lists changes on a locked installation too', function (): void {
    [$paths, $session] = changesInstallation(SchemaEditing::Locked);
    editSchemaFile($paths, 'models/news.json', '"label": "News"', '"label": "Latest news"');

    $response = operation($paths, $session, 'schema.changes');

    expect(json(operation($paths, $session, 'schema.status'), 'editable'))->toBeFalse()
        ->and($response->getStatusCode())->toBe(200)
        ->and(json($response, 'changes.0.kind'))->toBe('model.changed');
});

it('lets only those who manage the schema list its changes', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);
    $response = operation($paths, signIn($paths), 'schema.changes');

    expect($response->getStatusCode())->toBe(403)
        ->and(json($response, 'reason'))->toBe('forbidden');
});
