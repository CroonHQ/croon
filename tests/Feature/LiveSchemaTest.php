<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * Edits a schema file as an upload or a pull would, without applying it.
 */
function uploadSchemaEdit(Paths $paths, string $file, string $search, string $replace): void
{
    $path = $paths->schema($file);
    file_put_contents($path, str_replace($search, $replace, (string) file_get_contents($path)));
}

/**
 * API names of the models `schema.get` answers.
 *
 * @return list<mixed>
 */
function liveModelKeys(ContentFixture|Paths $at, string $session): array
{
    $paths = $at instanceof ContentFixture ? $at->paths : $at;
    $models = json(operation($paths, $session, 'schema.get'), 'models');

    return is_array($models) ? array_column($models, 'apiKey') : [];
}

it('serves the applied schema while a field renamed in the files is not applied', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    uploadSchemaEdit($content->paths, 'models/category.json', '"apiKey": "name"', '"apiKey": "title"');

    $response = $content->get('/api/content/category');
    $fields = json(operation($content->paths, $content->session, 'schema.get'), 'models.0.fields');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'data.0'))->toMatchArray(['id' => $tech, 'name' => 'Tech'])
        ->and(is_array($fields) ? array_column($fields, 'apiKey') : [])->toBe(['name'])
        ->and(json(operation($content->paths, $content->session, 'schema.changes'), 'changes.0.kind'))->toBe('field.changed');
});

it('serves no model that only the files have', function (): void {
    $content = ContentFixture::create();
    file_put_contents($content->paths->schema('models/page.json'), SchemaFiles::encode(new Model('m_page00000000', 'page', ModelKind::Collection, 'Pages', '', publicRead: true)));

    expect($content->get('/api/content/page')->getStatusCode())->toBe(404)
        ->and(liveModelKeys($content, $content->session))->not->toContain('page')
        ->and(json(operation($content->paths, $content->session, 'schema.changes'), 'changes.0.kind'))->toBe('model.added');
});

it('keeps serving content and the schema while the files are invalid', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    file_put_contents($content->paths->schema('models/broken.json'), '{');

    $site = $content->get('/api/content/category');
    $sync = $content->get('/api/sync', $content->contentToken());

    expect($site->getStatusCode())->toBe(200)
        ->and(json($site, 'data.0.id'))->toBe($tech)
        ->and($sync->getStatusCode())->toBe(200)
        ->and(operation($content->paths, $content->session, 'schema.get')->getStatusCode())->toBe(200)
        ->and(liveModelKeys($content, $content->session))->toContain('category', 'news', 'home')
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items.0'))->toBeArray()
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'valid'))->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'schema.changes'), 'errors'))->toBe(['models/broken.json' => 'invalid_json']);
});

it('shows no models uploaded to a fresh installation until they are applied', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $session = signIn($paths);
    testContainer($paths)->schemaFiles()->save(new Schema(), new Schema(
        [new Model('m_news00000000', 'news', ModelKind::Collection, 'News', '', publicRead: true)],
        [new Locale('ca', 'Català'), new Locale('en', 'English')],
    ));

    expect(liveModelKeys($paths, $session))->toBe([])
        ->and(json(operation($paths, $session, 'schema.get'), 'locales.0.code'))->toBe('ca')
        ->and(request('GET', '/api/content/news', $paths->root)->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $session, 'schema.changes'), 'changes.0.kind'))->toBe('model.added');
});

it('refuses to start a field conversion while changes from outside are pending', function (): void {
    $content = ContentFixture::create();
    uploadSchemaEdit($content->paths, 'models/category.json', '"label": "Categories"', '"label": "Topics"');

    $convert = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'type' => 'text']);
    $translate = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'localized' => true]);

    expect($convert->getStatusCode())->toBe(409)
        ->and(json($convert, 'reason'))->toBe('changes_pending')
        ->and(json($translate, 'reason'))->toBe('changes_pending')
        ->and(json(operation($content->paths, $content->session, 'jobs.list'), 'jobs'))->toBe([]);
});
