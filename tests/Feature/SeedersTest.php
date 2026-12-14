<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\SchemaEditing;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fixture's content with a `cover` image on news.
 *
 * @return array{0: ContentFixture, 1: string}
 */
function seederContent(): array
{
    $content = ContentFixture::create();

    return [$content, $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover'])];
}

/**
 * The seeder file of a record, decoded, or null when there is none.
 *
 * @return array<mixed>|null
 */
function seederFile(Paths $paths, string $apiKey, string $id): ?array
{
    $path = $paths->schema("seeders/{$apiKey}/{$id}.json");

    if (! is_file($path)) {
        return null;
    }

    $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);

    return is_array($data) ? $data : null;
}

/**
 * The rows of `schema_seeders`, by record ID.
 *
 * @return array<string, array<string, mixed>>
 */
function seederRows(Paths $paths): array
{
    $connection = testContainer($paths)->connection();
    $rows = [];

    foreach ($connection->fetchAll('SELECT * FROM ' . $connection->table('schema_seeders')) as $row) {
        $rows[is_string($row['id'] ?? null) ? $row['id'] : ''] = $row;
    }

    return $rows;
}

/**
 * Runs a job with `jobs.run` until it stops running or reports an error.
 */
function seederRun(Paths $paths, string $credentials, string $id): Response
{
    for ($run = 0; $run < 50; $run++) {
        $response = operation($paths, $credentials, 'jobs.run', ['id' => $id]);

        if (! in_array(json($response, 'job.state'), ['checking', 'converting'], true) || json($response, 'job.error') !== null) {
            return $response;
        }
    }

    throw new LogicException('The job did not stop running.');
}

/**
 * Starts applying what is pending, runs the check, and confirms it; returns
 * the job's ID.
 */
function seederConfirm(Paths $paths, string $credentials): string
{
    $hash = jsonText(operation($paths, $credentials, 'schema.changes'), 'hash');
    $id = jsonText(operation($paths, $credentials, 'schema.apply', ['hash' => $hash]), 'job.id');
    seederRun($paths, $credentials, $id);
    operation($paths, $credentials, 'jobs.confirm', ['id' => $id]);

    return $id;
}

/**
 * Applies what is pending, without a backup; the last answer of `jobs.run`.
 */
function seederApply(Paths $paths, string $credentials): Response
{
    return seederRun($paths, $credentials, seederConfirm($paths, $credentials));
}

function seederSchemaEditing(Paths $paths, SchemaEditing $editing): void
{
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $editing, $config->secret, $config->database));
}

it('writes the seeder of a published record, with its assets copied', function (): void {
    [$content, $cover] = seederContent();
    $paths = $content->paths;
    $folder = jsonText(operation($paths, $content->session, 'assetFolders.create', ['name' => 'Covers']), 'folder.id');
    $photo = MediaFiles::asset($paths, $content->session, 'Cover Photo.jpg', MediaFiles::jpeg());
    operation($paths, $content->session, 'assets.update', ['id' => $photo, 'alt' => ['ca' => 'Una foto', 'en' => 'A photo'], 'focalPoint' => ['x' => 0.25, 'y' => 0.5]]);
    operation($paths, $content->session, 'assets.move', ['ids' => [$photo], 'folder' => $folder]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Benvinguda', 'en' => 'Welcome'], 'price' => 3, 'cover' => $photo]);
    operation($paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'values' => ['price' => 4]]);

    $before = operation($paths, $content->session, 'records.get', ['id' => $id]);
    $marked = operation($paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    $file = seederFile($paths, 'news', $id);
    $stored = testContainer($paths)->records()->find($id);

    expect(json($before, 'initialData'))->toBeFalse()
        ->and($marked->getStatusCode())->toBe(200)
        ->and(json($marked, 'initialData'))->toBeTrue()
        ->and(json(operation($paths, $content->session, 'records.get', ['id' => $id]), 'initialData'))->toBeTrue()
        ->and($file)->toBe([
            'id' => $id,
            'modelId' => $content->newsModel,
            'status' => 'published',
            'locales' => null,
            'position' => $stored?->position,
            'values' => [
                $content->fields['title'] => ['ca' => 'Benvinguda', 'en' => 'Welcome'],
                $content->fields['price'] => 3,
                $content->fields['featured'] => false,
                $cover => $photo,
            ],
            'assets' => [[
                'id' => $photo,
                'file' => "assets/{$photo}/cover-photo.jpg",
                'name' => 'Cover Photo.jpg',
                'alt' => ['ca' => 'Una foto', 'en' => 'A photo'],
                'title' => [],
                'focalPoint' => ['x' => 0.25, 'y' => 0.5],
                'folder' => ['Covers'],
            ]],
        ])
        ->and(is_file($paths->schema("seeders/assets/{$photo}/cover-photo.jpg")))->toBeTrue()
        ->and(file_get_contents($paths->schema("seeders/assets/{$photo}/cover-photo.jpg")))->toBe(file_get_contents($paths->media("{$photo}/r2/cover-photo.jpg")));
});

it('writes the draft of a record without a published version, in its languages', function (): void {
    [$content] = seederContent();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false, locales: ['ca']);

    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $id]);

    expect(seederFile($content->paths, 'news', $id))->toMatchArray([
        'status' => 'draft',
        'locales' => ['ca'],
        'values' => [$content->fields['title'] => ['ca' => 'Esborrany'], $content->fields['featured'] => false],
        'assets' => [],
    ]);
});

it('marks only for those who manage the schema, where editing is open and nothing is pending', function (): void {
    [$content] = seederContent();
    $paths = $content->paths;
    $id = $content->record($content->categoryModel, ['name' => 'Cafè']);
    createUser($paths, Role::Editor, 'eve@example.com');
    $editor = signIn($paths, 'eve@example.com');

    $forbidden = operation($paths, $editor, 'seeders.mark', ['recordId' => $id]);
    $hidden = operation($paths, $editor, 'records.get', ['id' => $id]);
    $missing = operation($paths, $content->session, 'seeders.mark', ['recordId' => '019a8b7c-0000-7000-8000-000000000000']);
    $invalid = operation($paths, $content->session, 'seeders.mark', ['recordId' => 'cafe']);
    $model = $paths->schema('models/category.json');
    $original = (string) file_get_contents($model);
    file_put_contents($model, str_replace('"Categories"', '"Kinds"', $original));
    $pending = operation($paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    file_put_contents($model, $original);
    seederSchemaEditing($paths, SchemaEditing::Locked);
    $locked = operation($paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    $lockedUnmark = operation($paths, $content->session, 'seeders.unmark', ['recordId' => $id]);

    expect($forbidden->getStatusCode())->toBe(403)
        ->and(json($forbidden, 'reason'))->toBe('forbidden')
        ->and(body($hidden))->not->toHaveKey('initialData')
        ->and($missing->getStatusCode())->toBe(404)
        ->and(json($invalid, 'errors'))->toBe(['recordId' => 'invalid'])
        ->and($pending->getStatusCode())->toBe(409)
        ->and(json($pending, 'reason'))->toBe('changes_pending')
        ->and(json($locked, 'reason'))->toBe('schema_locked')
        ->and(json($lockedUnmark, 'reason'))->toBe('schema_locked')
        ->and(seederFile($paths, 'category', $id))->toBeNull();
});

it('writes the seeder again on every save and publication, and removes it on unmark and deletion', function (): void {
    [$content, $cover] = seederContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $other = $content->record($content->newsModel, ['title' => ['ca' => 'Altra', 'en' => 'Other'], 'cover' => $photo]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    operation($paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    operation($paths, $content->session, 'seeders.mark', ['recordId' => $other]);

    operation($paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'values' => ['title' => ['ca' => 'Adéu', 'en' => 'Bye'], 'cover' => $photo]]);
    $saved = seederFile($paths, 'news', $id);
    operation($paths, $content->session, 'records.publish', ['id' => $id]);
    $published = seederFile($paths, 'news', $id);
    operation($paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'values' => ['title' => ['ca' => 'Canvi sense publicar']]]);
    $changed = seederFile($paths, 'news', $id);
    $unmarked = operation($paths, $content->session, 'seeders.unmark', ['recordId' => $id]);
    $keptAsset = is_file($paths->schema("seeders/assets/{$photo}/photo.jpg"));
    operation($paths, $content->session, 'records.delete', ['id' => $other]);

    expect($saved)->toMatchArray(['status' => 'draft', 'values' => [$content->fields['title'] => ['ca' => 'Adéu', 'en' => 'Bye'], $content->fields['featured'] => false, $cover => $photo]])
        ->and(array_column(is_array($saved['assets'] ?? null) ? $saved['assets'] : [], 'id'))->toBe([$photo])
        ->and($published)->toMatchArray(['status' => 'published'])
        ->and($changed)->toBe($published)
        ->and(json($unmarked, 'initialData'))->toBeFalse()
        ->and(seederFile($paths, 'news', $id))->toBeNull()
        ->and($keptAsset)->toBeTrue()
        ->and(seederFile($paths, 'news', $other))->toBeNull()
        ->and(is_dir($paths->schema("seeders/assets/{$photo}")))->toBeFalse();
});

it('lists pending seeders in another installation and creates their records with the same IDs on apply', function (): void {
    [$content, $cover] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $folder = jsonText(operation($content->paths, $content->session, 'assetFolders.create', ['name' => 'Covers']), 'folder.id');
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    operation($content->paths, $content->session, 'assets.update', ['id' => $photo, 'alt' => ['ca' => 'Una foto']]);
    operation($content->paths, $content->session, 'assets.move', ['ids' => [$photo], 'folder' => $folder]);
    $draft = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false, locales: ['ca']);
    $category = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'category' => $category, 'cover' => $photo]);

    foreach ([$news, $draft, $category] as $id) {
        operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    }

    TemporaryInstallation::copySchema($content->paths, $production);
    $token = jsonText(operation($production, $content->session, 'contentTokens.create', ['name' => 'Site', 'preview' => false]), 'secret');
    $cursor = jsonText(request('GET', '/api/sync', $production->root, server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]), 'meta.cursor');
    $changes = operation($production, $content->session, 'schema.changes');
    $status = operation($production, $content->session, 'schema.status');
    $done = seederApply($production, $content->session);
    $records = testContainer($production)->records();
    $asset = testContainer($production)->assets()->find($photo);
    $history = operation($production, $content->session, 'schema.history');
    $synced = request('GET', '/api/sync?' . http_build_query(['cursor' => $cursor]), $production->root, server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]);
    $again = operation($production, $content->session, 'schema.apply', ['hash' => jsonText(operation($production, $content->session, 'schema.changes'), 'hash')]);

    expect(json($changes, 'inSync'))->toBeTrue()
        ->and(json($status, 'seeders'))->toBe(3)
        ->and(array_column((array) json($changes, 'seeders'), 'id'))->toBe([$category, $draft, $news])
        ->and(json($changes, 'seeders.2'))->toBe([
            'id' => $news,
            'file' => "seeders/news/{$news}.json",
            'model' => ['id' => $content->newsModel, 'apiKey' => 'news', 'label' => 'News'],
            'title' => 'Hola',
            'status' => 'published',
            'problems' => [],
            'notes' => [],
        ])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.seedProgress'))->toBe(['processed' => 3, 'total' => 3, 'created' => 3, 'skipped' => 0])
        ->and($records->find($news)?->published)->toBe([$content->fields['title'] => ['ca' => 'Hola', 'en' => 'Hello'], $content->fields['featured'] => false, $content->fields['category'] => $category, $cover => $photo])
        ->and($records->find($draft)?->published)->toBeNull()
        ->and($records->find($draft)?->draftLocales)->toBe(['ca'])
        ->and($records->find($category)?->published)->not->toBeNull()
        ->and($asset?->alt)->toBe(['ca' => 'Una foto'])
        ->and($asset?->folderId)->not->toBeNull()
        ->and(testContainer($production)->assetFolders()->path($asset?->folderId))->toBe(['Covers'])
        ->and(array_column(seederRows($production), 'outcome', 'id'))->toBe([$category => 'created', $draft => 'created', $news => 'created'])
        ->and(array_column((array) json($history, 'applications.0.summary.seeders'), 'outcome', 'id'))->toBe([$category => 'created', $draft => 'created', $news => 'created'])
        ->and(json($history, 'applications.0.summary.changes'))->toBe([])
        ->and(array_column((array) json($synced, 'data'), 'id'))->toBe([$category, $news])
        ->and(json(operation($production, $content->session, 'schema.changes'), 'seeders'))->toBe([])
        ->and(json($again, 'reason'))->toBe('nothing_pending');
});

it('creates a record whose values hold blocks', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $quote = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    operation($content->paths, $content->session, 'fields.create', ['modelId' => $quote, 'apiKey' => 'text', 'type' => 'text', 'label' => 'Text', 'required' => true]);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$quote]]]);
    $block = ['type' => 'quote', 'values' => ['text' => 'Hello']];
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Amb blocs', 'en' => 'With blocks'],
        'sections' => [$block],
    ]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);

    TemporaryInstallation::copySchema($content->paths, $production);
    $changes = operation($production, $content->session, 'schema.changes');
    seederApply($production, $content->session);

    expect(json($changes, 'seeders.0.problems'))->toBe([])
        ->and(json(operation($production, $content->session, 'records.get', ['id' => $news]), 'record.draft.sections.0.values'))->toBe(['text' => 'Hello']);
});

it('creates a record whose JSON holds objects as they were sent', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $content->addField($content->newsModel, ['apiKey' => 'data', 'type' => 'json', 'label' => 'Data']);
    $value = '{"empty":{},"list":[],"numbered":{"0":"a"}}';
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'data' => json_decode($value)]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);

    TemporaryInstallation::copySchema($content->paths, $production);
    seederApply($production, $content->session);

    expect((string) operation($production, $content->session, 'records.get', ['id' => $news])->getContent())->toContain($value);
});

it('carries the sample mark of the files a seeder uses to the installations that create them', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $sample = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]), 'asset.id');
    $real = MediaFiles::asset($content->paths, $content->session, 'Logo.png', MediaFiles::png());
    $id = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Lorem', 'en' => 'Lorem'], 'price' => 1, 'cover' => $sample], 'sample' => true, 'publish' => true]), 'record.id');
    $other = $content->record($content->newsModel, ['title' => ['ca' => 'Benvinguda', 'en' => 'Welcome'], 'price' => 2, 'cover' => $real]);

    foreach ([$id, $other] as $recordId) {
        operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $recordId]);
    }

    $assets = seederFile($content->paths, 'news', $id)['assets'] ?? [];

    TemporaryInstallation::copySchema($content->paths, $production);
    seederApply($production, $content->session);

    expect(array_column(is_array($assets) ? $assets : [], 'sample', 'id'))->toBe([$sample => true])
        ->and(testContainer($production)->assets()->find($sample)?->sample)->toBeTrue()
        ->and(testContainer($production)->assets()->find($real)?->sample)->toBeFalse();
});

it('carries the sample mark of a record to the installations that create it', function (): void {
    $content = ContentFixture::create();
    $production = TemporaryInstallation::copy($content->paths);
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Lorem'], 'sample' => true, 'publish' => true]), 'record.id');
    $real = $content->record($content->categoryModel, ['name' => 'Cafè']);

    foreach ([$sample, $real] as $id) {
        operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    }

    TemporaryInstallation::copySchema($content->paths, $production);
    seederApply($production, $content->session);
    $list = operation($content->paths, $content->session, 'records.list', ['modelId' => $content->categoryModel]);

    expect(seederFile($content->paths, 'category', $sample))->toMatchArray(['sample' => true])
        ->and(seederFile($content->paths, 'category', $real))->not->toHaveKey('sample')
        ->and(testContainer($production)->records()->find($sample)?->sample)->toBeTrue()
        ->and(testContainer($production)->records()->find($real)?->sample)->toBeFalse()
        ->and(json($list, 'initialData'))->toEqualCanonicalizing([$sample, $real]);
});

it('takes the sample mark out of the seeder of a sample kept as real content', function (): void {
    $content = ContentFixture::create();
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Lorem'], 'sample' => true, 'publish' => true]), 'record.id');
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $sample]);
    $before = seederFile($content->paths, 'category', $sample);
    operation($content->paths, $content->session, 'samples.keep', ['ids' => [$sample]]);

    expect($before)->toMatchArray(['sample' => true])
        ->and(seederFile($content->paths, 'category', $sample))->toBe(array_diff_key($before ?? [], ['sample' => true]));
});

it('tells which records of a list are initial data only to those who manage the schema', function (): void {
    $content = ContentFixture::create();
    $marked = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $content->record($content->categoryModel, ['name' => 'Te']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $marked]);
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');

    expect(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->categoryModel]), 'initialData'))->toBe([$marked])
        ->and(body(operation($content->paths, $editor, 'records.list', ['modelId' => $content->categoryModel])))->not->toHaveKey('initialData');
});

it('never touches a record that exists, and skips a singleton that has its record', function (): void {
    [$content] = seederContent();
    $kept = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $production = TemporaryInstallation::copy($content->paths);
    operation($production, $content->session, 'records.update', ['id' => $kept, 'version' => versionOf($production, $kept), 'values' => ['name' => 'Cafè de producció'], 'publish' => true]);
    $theirs = jsonText(operation($production, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => ['heading' => ['ca' => 'Inici']]]), 'record.id');
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Benvinguts']]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $kept]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $home]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');
    $done = seederApply($production, $content->session);
    $records = testContainer($production)->records();

    expect(array_column((array) json($changes, 'seeders'), 'id'))->toBe([$home])
        ->and(json($changes, 'seeders.0.notes'))->toBe([['code' => 'singleton_exists']])
        ->and(json($done, 'job.report.seedProgress'))->toBe(['processed' => 1, 'total' => 1, 'created' => 0, 'skipped' => 1])
        ->and($records->find($kept)?->draft)->toBe([$content->fields['name'] => 'Cafè de producció'])
        ->and($records->find($home))->toBeNull()
        ->and($records->find($theirs))->not->toBeNull()
        ->and(array_column(seederRows($production), 'outcome', 'id'))->toBe([$home => 'skipped'])
        ->and(json(operation($production, $content->session, 'schema.changes'), 'seeders'))->toBe([]);
});

it('carries a file of no known type, and one stored before its name counted, by their stored names', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'object', 'type' => 'media', 'label' => 'Object', 'settings' => ['kinds' => ['file']]]);
    $content->addField($content->newsModel, ['apiKey' => 'attachment', 'type' => 'media', 'label' => 'Attachment', 'settings' => ['kinds' => ['document']]]);
    $production = TemporaryInstallation::copy($content->paths);
    $model = MediaFiles::asset($content->paths, $content->session, 'Chair.glb', "glTF\x02\0\0\0binary");
    $text = MediaFiles::asset($content->paths, $content->session, 'notes.txt', "Notes\n");
    $connection = testContainer($content->paths)->connection();
    $connection->execute('UPDATE ' . $connection->table('assets') . " SET name = 'notes.js' WHERE id = :id", ['id' => $text]);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'object' => $model, 'attachment' => $text], locales: ['ca']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);
    TemporaryInstallation::copySchema($content->paths, $production);
    seederApply($production, $content->session);

    expect(testContainer($production)->assets()->find($model))->toMatchObject(['file' => 'chair.glb', 'mime' => 'application/octet-stream'])
        ->and(file_get_contents($production->media("{$model}/r1/file.bin")))->toBe("glTF\x02\0\0\0binary")
        ->and(testContainer($production)->assets()->find($text))->toMatchObject(['name' => 'notes.js', 'file' => 'notes.txt', 'mime' => 'text/plain']);
});

it('reuses an asset another installation already has by ID', function (): void {
    [$content, $cover] = seederContent();
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $production = TemporaryInstallation::copy($content->paths);
    operation($production, $content->session, 'assets.update', ['id' => $photo, 'alt' => ['ca' => 'De producció']]);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $photo]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $done = seederApply($production, $content->session);
    $connection = testContainer($production)->connection();

    expect(json($done, 'job.state'))->toBe('done')
        ->and($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('assets')))->toBe(1)
        ->and(testContainer($production)->assets()->find($photo)?->alt)->toBe(['ca' => 'De producció'])
        ->and(testContainer($production)->records()->find($news)?->published)->toMatchArray([$cover => $photo]);
});

it('refuses to apply while a seeder cannot run, and drops languages the project lacks', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $orphan = $content->record($content->categoryModel, ['name' => 'Òrfena']);
    $french = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], locales: ['ca']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $orphan]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $french]);
    TemporaryInstallation::copySchema($content->paths, $production);
    $orphanFile = $production->schema("seeders/category/{$orphan}.json");
    file_put_contents($orphanFile, str_replace($content->categoryModel, 'm_000000000000', (string) file_get_contents($orphanFile)));
    $frenchFile = $production->schema("seeders/news/{$french}.json");
    file_put_contents($frenchFile, str_replace('"ca"' . "\n", '"ca",' . "\n" . '        "fr"' . "\n", (string) file_get_contents($frenchFile)));
    file_put_contents($production->schema('seeders/news/broken.json'), '{');

    $broken = operation($production, $content->session, 'schema.changes');
    unlink($production->schema('seeders/news/broken.json'));
    $changes = operation($production, $content->session, 'schema.changes');
    $refused = operation($production, $content->session, 'schema.apply', ['hash' => jsonText($changes, 'hash')]);
    unlink($orphanFile);
    $done = seederApply($production, $content->session);

    expect(json($broken, 'valid'))->toBeFalse()
        ->and(json($broken, 'errors'))->toBe(['seeders/news/broken.json' => 'invalid_json'])
        ->and(json($changes, 'seeders.0.problems'))->toBe([['code' => 'model_missing', 'modelId' => 'm_000000000000']])
        ->and(json($changes, 'seeders.0.model'))->toBeNull()
        ->and(json($changes, 'seeders.1.notes'))->toBe([['code' => 'locales_dropped', 'locales' => ['fr']]])
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('seeder_invalid')
        ->and(array_column((array) json($refused, 'seeders'), 'id'))->toBe([$orphan])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(testContainer($production)->records()->find($french)?->publishedLocales)->toBe(['ca']);
});

it('keeps the seeders run when the seed stage fails, and goes on with the rest on the next apply', function (): void {
    [$content, $cover] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $category = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $photo]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $category]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);
    TemporaryInstallation::copySchema($content->paths, $production);
    $asset = $production->schema("seeders/assets/{$photo}/photo.jpg");
    $bytes = (string) file_get_contents($asset);

    $jobId = seederConfirm($production, $content->session);
    unlink($asset);
    $failed = seederRun($production, $content->session, $jobId);
    $between = operation($production, $content->session, 'schema.changes');
    file_put_contents($asset, $bytes);
    $done = seederApply($production, $content->session);
    $history = operation($production, $content->session, 'schema.history');
    $records = testContainer($production)->records();

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('seeder_invalid')
        ->and(json($failed, 'job.report.seedProgress'))->toBe(['processed' => 1, 'total' => 2, 'created' => 1, 'skipped' => 0])
        ->and(array_column((array) json($between, 'seeders'), 'id'))->toBe([$news])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and($records->find($category))->not->toBeNull()
        ->and($records->find($news)?->published)->toMatchArray([$cover => $photo])
        ->and(testContainer($production)->assets()->find($photo))->not->toBeNull()
        ->and(array_column(seederRows($production), 'job_id', 'id'))->toBe([$category => $jobId, $news => jsonText($done, 'job.id')])
        ->and(array_column((array) json($history, 'applications.0.summary.seeders'), 'id'))->toBe([$news])
        ->and(array_column((array) json($history, 'applications.1.summary.seeders'), 'id'))->toBe([$category]);
});

it('runs the pending seeders on the first apply of a fresh installation', function (): void {
    [$content] = seederContent();
    $category = $content->record($content->categoryModel, ['name' => 'Cafè']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $category]);
    $fresh = TemporaryInstallation::create(installed: true);
    createUser($fresh, Role::Developer);
    $session = signIn($fresh);
    TemporaryInstallation::copySchema($content->paths, $fresh);

    $changes = operation($fresh, $session, 'schema.changes');
    $done = seederApply($fresh, $session);

    expect(array_column((array) json($changes, 'seeders'), 'id'))->toBe([$category])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(testContainer($fresh)->records()->find($category)?->published)->toBe([$content->fields['name'] => 'Cafè'])
        ->and(json(operation($fresh, $session, 'schema.history'), 'applications.0.summary.seeders.0.outcome'))->toBe('created');
});

it('answers as missing a record of a model the actor cannot read', function (): void {
    [$content] = seederContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Structure',
        'permissions' => ['schema.manage', 'content.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $session = signIn($content->paths, 'grace@example.com');

    $mark = operation($content->paths, $session, 'seeders.mark', ['recordId' => $news]);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $news]);
    $unmark = operation($content->paths, $session, 'seeders.unmark', ['recordId' => $news]);

    expect($mark->getStatusCode())->toBe(404)
        ->and($unmark->getStatusCode())->toBe(404)
        ->and(seederFile($content->paths, 'news', $news))->not->toBeNull();
});

it('takes the mark off a seeder whose record this installation does not have', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $category = $content->record($content->categoryModel, ['name' => 'Cafè']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $category]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $unmarked = operation($production, $content->session, 'seeders.unmark', ['recordId' => $category]);
    $again = operation($production, $content->session, 'seeders.unmark', ['recordId' => $category]);

    expect(json($unmarked, 'initialData'))->toBeFalse()
        ->and(seederFile($production, 'category', $category))->toBeNull()
        ->and($again->getStatusCode())->toBe(404)
        ->and(json(operation($production, $content->session, 'schema.changes'), 'seeders'))->toBe([]);
});

it('refuses seeders whose assets an upload would refuse, whose languages are all unknown, or whose unique values clash with each other', function (): void {
    [$content] = seederContent();
    $content->addField($content->categoryModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true]]);
    $content->addField($content->newsModel, ['apiKey' => 'notes', 'type' => 'media', 'label' => 'Notes', 'settings' => ['kinds' => ['document']]]);
    $production = TemporaryInstallation::copy($content->paths);
    operation($production, $content->session, 'project.settings.update', ['maxUploadMb' => 1]);
    $notes = MediaFiles::asset($content->paths, $content->session, 'notes.txt', str_repeat('A', 1_100_000));
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'notes' => $notes], publish: false, locales: ['ca']);
    $first = $content->record($content->categoryModel, ['name' => 'Cafè', 'code' => 'a']);
    $second = $content->record($content->categoryModel, ['name' => 'Te', 'code' => 'b']);

    foreach ([$news, $first, $second] as $id) {
        operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $id]);
    }

    TemporaryInstallation::copySchema($content->paths, $production);
    $secondFile = $production->schema("seeders/category/{$second}.json");
    file_put_contents($secondFile, str_replace('"b"', '"a"', (string) file_get_contents($secondFile)));
    $newsFile = $production->schema("seeders/news/{$news}.json");
    file_put_contents($newsFile, str_replace('"ca"' . "\n", '"fr"' . "\n", (string) file_get_contents($newsFile)));

    $changes = operation($production, $content->session, 'schema.changes');
    $problems = array_column((array) json($changes, 'seeders'), 'problems', 'id');
    $refused = operation($production, $content->session, 'schema.apply', ['hash' => jsonText($changes, 'hash')]);

    expect($problems[$first] ?? null)->toBe([])
        ->and($problems[$second] ?? null)->toBe([['code' => 'not_unique', 'errors' => ['code' => 'not_unique']]])
        ->and($problems[$news] ?? null)->toBe([
            ['code' => 'locales_unknown', 'locales' => ['fr']],
            ['code' => 'asset_invalid', 'asset' => $notes, 'file' => "assets/{$notes}/notes.txt", 'errors' => ['size' => 'too_large']],
        ])
        ->and(json($refused, 'reason'))->toBe('seeder_invalid');
});

it('says in the status when a seeder file does not read, and counts pending seeders cheaply', function (): void {
    [$content] = seederContent();
    $production = TemporaryInstallation::copy($content->paths);
    $category = $content->record($content->categoryModel, ['name' => 'Cafè']);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $category]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $counted = operation($production, $content->session, 'schema.status');
    file_put_contents($production->schema('seeders/category/broken.json'), '{');
    $broken = operation($production, $content->session, 'schema.status');

    expect(json($counted, 'seeders'))->toBe(1)
        ->and(json($counted, 'valid'))->toBeTrue()
        ->and(json($broken, 'valid'))->toBeFalse()
        ->and(json($broken, 'errors'))->toBe(['seeders/category/broken.json' => 'invalid_json'])
        ->and(json($broken, 'inSync'))->toBeTrue();
});
