<?php

declare(strict_types=1);

use Croon\Update\Maintenance;

it('is on from entering until leaving, and lapses by itself', function (): void {
    $file = sys_get_temp_dir() . '/croon-maintenance-' . bin2hex(random_bytes(6)) . '.json';
    $maintenance = new Maintenance($file);
    $now = new DateTimeImmutable('2026-11-17 10:00:00');

    expect($maintenance->isOn($now))->toBeFalse();

    $maintenance->enter($now, 'update');

    expect($maintenance->isOn($now->modify('+1 minute')))->toBeTrue()
        ->and($maintenance->isOn($now->modify('+' . Maintenance::MAX_SECONDS . ' seconds')))->toBeFalse();

    $maintenance->leave();

    expect($maintenance->isOn($now))->toBeFalse()->and(file_exists($file))->toBeFalse();
});

it('lets the panel follow an update and holds back the rest', function (string $path, bool $allowed): void {
    expect(Maintenance::allows($path))->toBe($allowed);
})->with([
    ['/api/health', true],
    ['/api/auth/login', true],
    ['/api/project', true],
    ['/api/project/logo/logo-1.png', true],
    ['/api/admin/me.get', true],
    ['/api/admin/updates.run', true],
    ['/admin/updates', true],
    ['/admin', true],
    ['/api/mcp', true],
    ['/api/content/post', false],
    ['/api/content', false],
    ['/api/admin/records.update', false],
    ['/api/admin/uploads', false],
    ['/media/019a8b7c-0000-7000-8000-000000000000/r1/w640/a.webp', false],
    ['/install/', false],
    ['/api/admin/updates.run/../records.update', false],
]);

it('runs only the operations that follow and finish an update', function (string $operation, bool $runs): void {
    expect(Maintenance::runs($operation))->toBe($runs);
})->with([
    ['updates.status', true],
    ['updates.run', true],
    ['me.get', true],
    ['records.update', false],
    ['schema.get', false],
    ['updates.run/../records.update', false],
]);

it('lets a restore be followed, and sites read until it replaces anything', function (string $path, string $reason, bool $held): void {
    expect(Maintenance::holds($path, $reason))->toBe($held);
})->with([
    ['/api/content/post', Maintenance::RESTORING, false],
    ['/api/sync', Maintenance::RESTORING, false],
    ['/media/019a8b7c-0000-7000-8000-000000000000/r1/w640/a.webp', Maintenance::RESTORING, false],
    ['/api/admin/backups.run', Maintenance::RESTORING, false],
    ['/api/admin/records.update', Maintenance::RESTORING, true],
    ['/api/admin/backups.create', Maintenance::RESTORING, true],
    ['/api/forms/contact', Maintenance::RESTORING, true],
    ['/api/admin/backups.run', Maintenance::RESTORE, false],
    ['/api/admin/backups.cancel', Maintenance::RESTORE, false],
    ['/api/content/post', Maintenance::RESTORE, true],
    ['/api/admin/backups.run', 'update', true],
    ['/api/content/post', 'update', true],
    ['/api/admin/updates.run', Maintenance::RESTORE, false],
]);

it('stays on while a restore stopped halfway, and is left only for its own reasons', function (): void {
    $file = sys_get_temp_dir() . '/croon-maintenance-' . bin2hex(random_bytes(6)) . '.json';
    $journal = $file . '.journal';
    $maintenance = new Maintenance($file, restoreJournal: $journal);
    $now = new DateTimeImmutable('2026-12-12 10:00:00');
    $lapsed = $now->modify('+' . Maintenance::MAX_SECONDS . ' seconds');
    touch($journal);

    $maintenance->enter($now, Maintenance::RESTORE);

    expect($maintenance->reason($lapsed))->toBe(Maintenance::RESTORE);

    unlink($journal);

    expect($maintenance->isOn($lapsed))->toBeFalse();

    $maintenance->leaveFor(Maintenance::RESTORING);

    expect(file_exists($file))->toBeTrue();

    $maintenance->leaveFor(Maintenance::RESTORING, Maintenance::RESTORE);

    expect(file_exists($file))->toBeFalse();
});
