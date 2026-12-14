<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Database\Migrator;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Field;
use Croon\Schema\Migrations\MigrationFiles;
use Croon\Schema\Migrations\MigrationLog;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Presentation;
use Croon\Support\SystemClock;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Validation\ValidationFailed;

function migrationField(string $type, bool $localized = false): Field
{
    return new Field('f_body00000000', 'body', $type, 'Body', false, $localized, null, [], [], new Presentation('', '', 'input', 12));
}

it('names a migration after when it was made and its description', function (): void {
    $id = SchemaMigration::newId(new DateTimeImmutable('2026-11-21 22:45:00', new DateTimeZone('Europe/Madrid')));
    $migration = SchemaMigration::create($id, 'Convert News › Body from longText to text', null, null, [
        MigrationStep::convertField('m_news00000000', migrationField('longText')->toArray(), migrationField('text'), 'text', []),
    ]);

    expect($id)->toMatch('/^20261121T214500Z-[0-9a-f]{8}$/')
        ->and($migration->file)->toBe("migrations/{$id}-convert-news-body-from-longtext-to-text.json")
        ->and($migration->createdAt)->toBe('2026-11-21T21:45:00Z');
});

it('reads back the migrations it writes, in file order', function (): void {
    $paths = TemporaryInstallation::create();
    $files = new MigrationFiles($paths->schema());
    $second = SchemaMigration::create('20261121T214501Z-00000002', 'Translate', null, null, [
        MigrationStep::translateField('m_news00000000', migrationField('text')->toArray(), migrationField('text', true), null, true),
    ]);
    $first = SchemaMigration::create('20261121T214500Z-00000001', 'Convert', str_repeat('a', 64), null, [
        MigrationStep::convertField('m_news00000000', migrationField('longText')->toArray(), migrationField('text'), 'text', []),
    ]);

    $files->write($second);
    $files->write($first);
    $files->write($first);
    $read = $files->read();

    expect($read['errors'])->toBe([])
        ->and(glob($paths->schema('migrations/*.json')) ?: [])->toHaveCount(2)
        ->and(array_map(static fn(SchemaMigration $migration): string => $migration->id, $read['migrations']))->toBe(['20261121T214500Z-00000001', '20261121T214501Z-00000002'])
        ->and(CanonicalJson::encode($read['migrations'][1] ?? null))->toBe(CanonicalJson::encode($second));
});

it('refuses migration files that do not read as one', function (mixed $data, string $file, array $errors): void {
    expect(static fn() => SchemaMigration::read($data, $file))->toThrow(ValidationFailed::class);

    try {
        SchemaMigration::read($data, $file);
    } catch (ValidationFailed $exception) {
        expect($exception->errors)->toBe($errors);
    }
})->with([
    'a name that is not its ID' => [
        ['id' => '20261121T214500Z-00000001', 'createdAt' => '2026-11-21T21:45:00Z', 'description' => 'D', 'fromHash' => null, 'toHash' => null, 'steps' => [['kind' => 'deleteModel', 'modelId' => 'm_news00000000', 'apiKey' => 'news', 'from' => ['id' => 'm_news00000000']]]],
        'migrations/other.json',
        ['id' => 'file_name_mismatch'],
    ],
    'no steps and an unknown key' => [
        ['id' => '20261121T214500Z-00000001', 'createdAt' => '2026-11-21T21:45:00Z', 'description' => 'D', 'steps' => [], 'extra' => true],
        'migrations/20261121T214500Z-00000001.json',
        ['extra' => 'unknown', 'steps' => 'invalid'],
    ],
    'a step of an unknown kind' => [
        ['id' => '20261121T214500Z-00000001', 'createdAt' => '2026-11-21T21:45:00Z', 'description' => 'D', 'steps' => [['kind' => 'dropTable']]],
        'migrations/20261121T214500Z-00000001.json',
        ['steps.0.kind' => 'invalid'],
    ],
    'a field step whose definitions are of another field' => [
        ['id' => '20261121T214500Z-00000001', 'createdAt' => '2026-11-21T21:45:00Z', 'description' => 'D', 'steps' => [[
            'kind' => 'translateField', 'modelId' => 'm_news00000000', 'fieldId' => 'f_body00000000',
            'from' => ['id' => 'f_other0000000', 'type' => 'text', 'localized' => false], 'to' => ['id' => 'f_body00000000', 'type' => 'text', 'localized' => true],
            'localized' => 'yes', 'copyToAll' => false,
        ]]],
        'migrations/20261121T214500Z-00000001.json',
        ['steps.0.from' => 'invalid', 'steps.0.localized' => 'invalid'],
    ],
]);

it('refuses a field step whose definitions disagree with what it does', function (): void {
    $step = static fn(array $overrides, string ...$without): array => [
        'id' => '20261121T214500Z-00000001',
        'createdAt' => '2026-11-21T21:45:00Z',
        'description' => 'D',
        'steps' => [array_diff_key([
            'kind' => 'convertField', 'modelId' => 'm_news00000000', 'fieldId' => 'f_body00000000',
            'from' => ['id' => 'f_body00000000', 'type' => 'longText', 'localized' => false],
            'to' => ['id' => 'f_body00000000', 'type' => 'text', 'localized' => false],
            'type' => 'text', 'settings' => [],
            ...$overrides,
        ], array_flip($without))],
    ];
    $errors = static function (array $data): array {
        try {
            SchemaMigration::read($data, 'migrations/20261121T214500Z-00000001.json');
        } catch (ValidationFailed $exception) {
            return $exception->errors;
        }

        return [];
    };

    expect($errors($step([])))->toBe([])
        ->and($errors($step(['type' => 'slug'])))->toBe(['steps.0.to.type' => 'mismatch'])
        ->and($errors($step(['to' => ['id' => 'f_body00000000', 'type' => 'text', 'localized' => true]])))->toBe(['steps.0.to.localized' => 'mismatch'])
        ->and($errors($step([
            'kind' => 'translateField',
            'to' => ['id' => 'f_body00000000', 'type' => 'longText', 'localized' => false],
            'localized' => true, 'fromLocale' => null, 'copyToAll' => false,
        ], 'type', 'settings')))->toBe(['steps.0.to.localized' => 'mismatch']);
});

it('removes a migration it wrote when the change it goes with is not written, and only then', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $container = testContainer($paths);
    (new Migrator($container->connection()))->migrate();
    $files = new MigrationFiles($paths->schema());
    $writer = new MigrationWriter($files, new MigrationLog($container->connection()), Environment::Development, new SystemClock());
    $migration = SchemaMigration::create('20261121T214500Z-00000001', 'Delete', null, null, [
        MigrationStep::convertField('m_news00000000', migrationField('longText')->toArray(), migrationField('text'), 'text', []),
    ]);
    $actor = ['type' => 'user', 'id' => '019a8b7c-0000-7000-8000-000000000001', 'name' => 'Ada'];

    $undo = $writer->write($migration, null, $actor, []);
    $again = $writer->write($migration, null, $actor, []);
    $again();
    $kept = glob($paths->schema('migrations/*.json')) ?: [];
    $undo();

    expect($kept)->toHaveCount(1)
        ->and(glob($paths->schema('migrations/*.json')) ?: [])->toBe([]);
});
