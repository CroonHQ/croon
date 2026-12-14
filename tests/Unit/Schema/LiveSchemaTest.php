<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Schema\Field;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * An installed temporary installation whose files and applied schema both
 * hold `$schema`.
 */
function liveSchemaContainer(Schema $schema): Container
{
    $container = testContainer(TemporaryInstallation::create(installed: true));
    $container->schemaFiles()->save(new Schema(), $schema);
    $container->schemaState()->markApplied($schema);

    return $container;
}

function liveNews(string $label = 'News'): Model
{
    return new Model('m_news00000000', 'news', ModelKind::Collection, $label, '', [new Field('f_title0000000', 'title', 'text', 'Title', false, false, null, [], [], new Presentation('', '', 'input'))]);
}

it('runs on the applied schema while the files hold changes not applied', function (): void {
    $applied = new Schema([liveNews()]);
    $container = liveSchemaContainer($applied);
    $container->schemaFiles()->save($applied, new Schema([liveNews('Latest news'), new Model('m_page00000000', 'page', ModelKind::Collection, 'Pages', '')]));

    $live = $container->liveSchema()->load();

    expect($live->hash())->toBe($applied->hash())
        ->and($live->model('m_news00000000')?->label)->toBe('News')
        ->and($live->model('m_page00000000'))->toBeNull();
});

it('keeps running on the applied schema while the files are invalid', function (): void {
    $applied = new Schema([liveNews()]);
    $container = liveSchemaContainer($applied);
    file_put_contents($container->paths->schema('models/broken.json'), '{');

    expect($container->liveSchema()->load()->hash())->toBe($applied->hash());
});

it('runs without models in the languages of the files until a schema is applied', function (): void {
    $container = testContainer(TemporaryInstallation::create(installed: true));
    $container->schemaFiles()->save(new Schema(), new Schema([liveNews()], [new Locale('ca', 'Català'), new Locale('en', 'English')]));

    $live = $container->liveSchema()->load();

    expect($live->models())->toBe([])
        ->and($live->locales)->toEqual([new Locale('ca', 'Català'), new Locale('en', 'English')]);
});

it('keeps the languages of a valid project file when the models are invalid before the first apply', function (): void {
    $container = testContainer(TemporaryInstallation::create(installed: true));
    $container->schemaFiles()->save(new Schema(), new Schema(locales: [new Locale('ca', 'Català')]));
    file_put_contents($container->paths->schema('models/broken.json'), '{');

    expect($container->liveSchema()->load()->locales)->toEqual([new Locale('ca', 'Català')]);
});

it('runs on the default languages when the project file is invalid before the first apply', function (): void {
    $container = testContainer(TemporaryInstallation::create(installed: true));
    $container->schemaFiles()->save(new Schema(), new Schema([liveNews()], [new Locale('ca', 'Català')]));
    file_put_contents($container->paths->schema(SchemaFiles::PROJECT_FILE), '{');

    $live = $container->liveSchema()->load();

    expect($live->models())->toBe([])
        ->and($live->locales)->toEqual((new Schema())->locales);
});

it('runs on the files when an older installation keeps no snapshot', function (): void {
    $applied = new Schema([liveNews()]);
    $container = liveSchemaContainer($applied);
    $connection = $container->connection();
    $connection->execute('DELETE FROM ' . $connection->table('schema_snapshot'));
    $container->schemaFiles()->save($applied, new Schema([liveNews('Latest news')]));

    expect($container->liveSchema()->load()->model('m_news00000000')?->label)->toBe('Latest news');
});

it('runs on the files when the snapshot no longer reads', function (): void {
    $container = liveSchemaContainer(new Schema([liveNews()]));
    $connection = $container->connection();
    $connection->execute('UPDATE ' . $connection->table('schema_snapshot') . ' SET files = :files', ['files' => '{"models/news.json":"{"}']);

    expect($container->schemaFiles()->applied($container->schemaState()))->toBeNull()
        ->and($container->liveSchema()->load()->model('m_news00000000')?->label)->toBe('News');
});

it('reports invalid files when it has to run on them', function (): void {
    $container = liveSchemaContainer(new Schema([liveNews()]));
    $connection = $container->connection();
    $connection->execute('DELETE FROM ' . $connection->table('schema_snapshot'));
    file_put_contents($container->paths->schema('models/broken.json'), '{');

    expect(fn() => $container->liveSchema()->load())->toThrow(SchemaInvalid::class);
});
