<?php

declare(strict_types=1);

use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupReason;
use Croon\Backups\BackupVerifier;
use Croon\Backups\CroonTables;
use Croon\Container;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobState;
use Croon\Log\ErrorLogLogger;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

it('lists every table a fresh installation has, each with a primary key', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    (new Container($paths))->connection();
    $database = new PDO('sqlite:' . $paths->storage('database.sqlite'));
    $names = ($database->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'croon\\_%' ESCAPE '\\' ORDER BY name") ?: throw new LogicException())->fetchAll(PDO::FETCH_COLUMN);
    $tables = array_map(static fn(mixed $name): string => substr(is_string($name) ? $name : '', strlen('croon_')), $names);

    expect($tables)->toBe(CroonTables::ALL);

    foreach (CroonTables::ALL as $table) {
        $name = 'croon_' . $table;
        $keys = ($database->query("SELECT COUNT(*) FROM pragma_table_info('{$name}') WHERE pk > 0") ?: throw new LogicException())->fetchColumn();
        expect($keys)->toBeGreaterThan(0, "{$name} has no primary key");
    }
});

it('dumps the tables of packages whose migrations ran here, and no other application\'s', function (): void {
    $tables = ['croon_users', 'croon_records', 'croon_pro_forms', 'croon_acmepolls_votes', 'croon_shop_orders', 'croon_pro', 'croon_product_list', 'other_pro_forms', 'wp_users'];
    $migrations = ['2026_11_01_000001_create_users', 'pro.2026_11_30_000001_create_form_tables', 'pro.2026_12_01_000001_create_export_tables', 'acmepolls.2026_create_votes'];

    expect(CroonTables::among($tables, 'croon_', $migrations))->toBe(['croon_acmepolls_votes', 'croon_pro_forms', 'croon_records', 'croon_users'])
        ->and(CroonTables::among($tables, 'croon_', ['2026_11_01_000001_create_users']))->toBe(['croon_records', 'croon_users'])
        ->and(CroonTables::among(['pro_forms', 'users'], '', $migrations))->toBe(['pro_forms', 'users']);
});

it('completes a backup whose last batch moved it into place but was never saved', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $admin = createUser($paths, Role::Admin);
    $container = new Container($paths);
    $builder = new BackupBuilder($paths, $container->config(), $container->connection(), $container->jobs(), $container->backupStore(), $container->projectSettings(), $container->contentCounter(), new ErrorLogLogger());
    $job = $builder->start(false, BackupReason::manual(), $admin->id, new DateTimeImmutable());

    // The batch's transaction rolls back after the archive moved: the job is not saved.
    $first = $builder->run($job, new BatchLimits());
    $again = $builder->run($job, new BatchLimits());
    $backups = $container->backupStore()->all();

    expect($first->state)->toBe(JobState::Done)
        ->and($again->state)->toBe(JobState::Done)
        ->and($again->error)->toBeNull()
        ->and($again->report['backup'] ?? null)->toBe($first->report['backup'] ?? null)
        ->and($backups)->toHaveCount(1)
        ->and(glob($paths->storage('backups/work/*')))->toBe([]);

    $container->jobs()->save($again);
    $verifier = new BackupVerifier($container->jobs(), $container->backupStore(), $container->clock, new ErrorLogLogger());
    $verification = $verifier->run($verifier->start($backups[0]->file, $admin->id), new BatchLimits());
    expect($verification->report['valid'] ?? null)->toBeTrue();
});
