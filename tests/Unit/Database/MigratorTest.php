<?php

declare(strict_types=1);

use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrations\AddRecordFirstPublished;
use Croon\Database\Migrations\AddRecordLocales;
use Croon\Database\Migrations\AddRecordPending;
use Croon\Database\Migrations\AddRecordPosition;
use Croon\Database\Migrations\AddRecordPublishedUpdated;
use Croon\Database\Migrations\ClearUnpublishedPending;
use Croon\Database\Migrations\CreateSpentRefreshTokensTable;
use Croon\Database\Migrations\CreateUsersTable;
use Croon\Database\Migrations\Migrations;
use Croon\Database\Migrator;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * @return list<string>
 */
function migrationIds(): array
{
    return array_map(static fn(Migration $migration): string => $migration->id(), Migrations::all());
}

it('runs each migration once', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $migrator = new Migrator($connection);

    expect($migrator->migrate())->toBe(migrationIds())
        ->and($migrator->migrate())->toBe([])
        ->and($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('users')))->toBe(0);
});

it('prefixes every table', function (): void {
    $connection = Connection::open(DatabaseConfig::sqlite(prefix: 'site_'), TemporaryInstallation::create()->root);
    (new Migrator($connection))->migrate();

    $tables = array_column($connection->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"), 'name');

    expect($tables)->toBe([
        'site_agent_connections',
        'site_api_tokens',
        'site_asset_folders',
        'site_assets',
        'site_confirmation_grants',
        'site_content_changes',
        'site_content_tokens',
        'site_deploy_builds',
        'site_job_values',
        'site_jobs',
        'site_locks',
        'site_login_attempts',
        'site_migrations',
        'site_oauth_clients',
        'site_oauth_codes',
        'site_operation_log',
        'site_package_imports',
        'site_record_revisions',
        'site_record_schedules',
        'site_record_values',
        'site_records',
        'site_roles',
        'site_schema_applications',
        'site_schema_migrations',
        'site_schema_seeders',
        'site_schema_snapshot',
        'site_schema_state',
        'site_sessions',
        'site_settings',
        'site_spent_refresh_tokens',
        'site_sync_state',
        'site_user_links',
        'site_user_preferences',
        'site_users',
        'site_webhook_deliveries',
        'site_webhooks',
    ]);
});

it('brings an older installation up to date on first use', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    (new Migrator($connection, [new CreateUsersTable()]))->migrate();

    expect((new Migrator($connection))->migrateIfPending($paths->storage('migrate.lock')))
        ->toBe(array_slice(migrationIds(), 1))
        ->and((new Migrator($connection))->migrateIfPending($paths->storage('migrate.lock')))->toBe([]);
});

it('adds record languages once, even when the migration runs again', function (): void {
    $connection = Connection::open(DatabaseConfig::sqlite(prefix: 'site_'), TemporaryInstallation::create()->root);
    (new Migrator($connection))->migrate();
    (new AddRecordLocales())->up($connection);

    $columns = array_column($connection->fetchAll("SELECT name FROM pragma_table_info('site_records')"), 'name');

    expect($columns)->toContain('draft_locales', 'published_locales');
});

it('starts when published versions last changed with their latest publication', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    (new Migrator($connection, array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddRecordPublishedUpdated))))->migrate();
    $connection->execute(
        'INSERT INTO ' . $connection->table('records') . " (id, model_id, draft, published, created_by, updated_by, created_at, updated_at, published_at)
        VALUES ('019a8b7c-0000-7000-8000-000000000001', 'm_1', '{}', '{}', 'u', 'u', '2026-01-01 00:00:00', '2026-01-03 00:00:00', '2026-01-02 00:00:00'),
        ('019a8b7c-0000-7000-8000-000000000002', 'm_1', '{}', NULL, 'u', 'u', '2026-01-01 00:00:00', '2026-01-03 00:00:00', NULL)",
    );
    (new Migrator($connection))->migrate();

    expect(array_column($connection->fetchAll('SELECT published_updated_at FROM ' . $connection->table('records') . ' ORDER BY id'), 'published_updated_at'))
        ->toBe(['2026-01-02 00:00:00', null]);
});

it('keeps the refresh token each agent connection replaced last as spent, once', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    (new Migrator($connection, array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof CreateSpentRefreshTokensTable))))->migrate();
    $connection->execute(
        'INSERT INTO ' . $connection->table('agent_connections') . " (id, client_key, client_name, user_id, role, destructive, access_hash, access_expires_at, refresh_hash, previous_refresh_hash, expires_at, created_at)
        VALUES ('019a8b7c-0000-7000-8000-000000000001', 'c', 'Agent', 'u', 'developer', 'ask', 'a1', '2026-01-01 00:00:00', 'r1', 'p1', '2026-03-01 00:00:00', '2026-01-01 00:00:00'),
        ('019a8b7c-0000-7000-8000-000000000002', 'c', 'Agent', 'u', 'developer', 'ask', 'a2', '2026-01-01 00:00:00', 'r2', NULL, '2026-03-01 00:00:00', '2026-01-01 00:00:00')",
    );
    (new Migrator($connection))->migrate();
    (new CreateSpentRefreshTokensTable())->up($connection);

    expect($connection->fetchAll('SELECT refresh_hash, connection_id FROM ' . $connection->table('spent_refresh_tokens')))
        ->toBe([['refresh_hash' => 'p1', 'connection_id' => '019a8b7c-0000-7000-8000-000000000001']]);
});

it('adds the first publication to an installation with records, leaving theirs unknown', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $older = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddRecordFirstPublished && ! $migration instanceof ClearUnpublishedPending));
    (new Migrator($connection, $older))->migrate();
    $connection->execute(
        'INSERT INTO ' . $connection->table('records') . " (id, model_id, draft, published, created_by, updated_by, created_at, updated_at, published_at)
        VALUES ('019a8b7c-0000-7000-8000-000000000001', 'm_1', '{}', '{}', 'u', 'u', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-02 00:00:00')",
    );

    expect((new Migrator($connection))->migrate())->toBe(['2026_11_16_000010_add_record_first_published', (new ClearUnpublishedPending())->id()])
        ->and($connection->fetchValue('SELECT first_published_at FROM ' . $connection->table('records')))->toBeNull();
});

it('backfills which records are pending, telling real changes from values stored in another order', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $older = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddRecordPending && ! $migration instanceof ClearUnpublishedPending));
    (new Migrator($connection, $older))->migrate();
    $rows = [
        'draft' => ['{"f_a":"Cafe"}', null, null, null],
        'same' => ['{"f_a":"Cafe","f_b":1}', '{"f_a":"Cafe","f_b":1}', null, null],
        'reordered' => ['{"f_b":1,"f_a":"Cafe"}', '{"f_a":"Cafe","f_b":1}', null, null],
        'accent' => ['{"f_a":"Café"}', '{"f_a":"Cafe"}', null, null],
        'locales' => ['{"f_a":"Cafe"}', '{"f_a":"Cafe"}', '["ca","en"]', '["ca"]'],
    ];
    $index = 0;

    foreach ($rows as [$draft, $published, $draftLocales, $publishedLocales]) {
        $connection->execute(
            'INSERT INTO ' . $connection->table('records') . ' (id, model_id, draft, published, draft_locales, published_locales, created_by, updated_by, created_at, updated_at, published_at)'
            . " VALUES (:id, 'm_1', :draft, :published, :draft_locales, :published_locales, 'u', 'u', '2026-01-01 00:00:00', '2026-01-01 00:00:00', NULL)",
            ['id' => sprintf('019a8b7c-0000-7000-8000-%012d', ++$index), 'draft' => $draft, 'published' => $published, 'draft_locales' => $draftLocales, 'published_locales' => $publishedLocales],
        );
    }

    expect((new Migrator($connection))->migrate())->toBe(['2026_11_17_000019_add_record_pending', (new ClearUnpublishedPending())->id()])
        ->and(array_column($connection->fetchAll('SELECT pending FROM ' . $connection->table('records') . ' ORDER BY id'), 'pending'))
        ->toEqual([1, 0, 0, 1, 1]);
});

it('numbers the records of an existing installation in the order each model\'s were created', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $older = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddRecordPosition));
    (new Migrator($connection, $older))->migrate();
    $rows = [
        ['019a8b7c-0000-7000-8000-000000000003', 'm_a', '2026-01-01 00:00:00'],
        ['019a8b7c-0000-7000-8000-000000000001', 'm_b', '2026-01-03 00:00:00'],
        ['019a8b7c-0000-7000-8000-000000000002', 'm_a', '2026-01-02 00:00:00'],
        ['019a8b7c-0000-7000-8000-000000000004', 'm_a', '2026-01-02 00:00:00'],
    ];

    foreach ($rows as [$id, $model, $created]) {
        $connection->execute(
            'INSERT INTO ' . $connection->table('records') . ' (id, model_id, draft, created_by, updated_by, created_at, updated_at)'
            . " VALUES (:id, :model, '{}', 'u', 'u', :created, :created)",
            ['id' => $id, 'model' => $model, 'created' => $created],
        );
    }

    expect((new Migrator($connection))->migrate())->toBe([(new AddRecordPosition())->id()])
        ->and($connection->fetchAll('SELECT id, position FROM ' . $connection->table('records') . ' ORDER BY id'))->toEqual([
            ['id' => '019a8b7c-0000-7000-8000-000000000001', 'position' => 1024],
            ['id' => '019a8b7c-0000-7000-8000-000000000002', 'position' => 2048],
            ['id' => '019a8b7c-0000-7000-8000-000000000003', 'position' => 1024],
            ['id' => '019a8b7c-0000-7000-8000-000000000004', 'position' => 3072],
        ]);

    (new AddRecordPosition())->up($connection);

    expect($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('records') . ' WHERE position = 0'))->toBe(0);
});

it('numbers a model with more records than one batch, in order', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $older = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddRecordPosition));
    (new Migrator($connection, $older))->migrate();

    foreach (range(1, 450) as $index) {
        $connection->execute(
            'INSERT INTO ' . $connection->table('records') . ' (id, model_id, draft, created_by, updated_by, created_at, updated_at)'
            . " VALUES (:id, 'm_a', '{}', 'u', 'u', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            ['id' => sprintf('019a8b7c-0000-7000-8000-%012d', $index)],
        );
    }

    (new Migrator($connection))->migrate();
    $positions = array_map(static fn(mixed $position): int => is_numeric($position) ? (int) $position : 0, array_column($connection->fetchAll('SELECT position FROM ' . $connection->table('records') . ' ORDER BY id'), 'position'));

    expect($positions)->toBe(array_map(static fn(int $index): int => $index * 1024, range(1, 450)));
});
