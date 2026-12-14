<?php

declare(strict_types=1);

use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Database\Migrations\AddAssetSearchText;
use Croon\Database\Migrations\CreateAssetsTable;
use Croon\Database\Migrator;
use Croon\Tests\Support\TemporaryInstallation;

it('fills the search text of a library larger than one chunk, skipping assets already filled', function (): void {
    $connection = Connection::open(DatabaseConfig::sqlite(), TemporaryInstallation::create()->root);
    (new Migrator($connection, [new CreateAssetsTable()]))->migrate();
    $table = $connection->table('assets');
    $assets = [
        5 => ['Écran.png', '{"ca":"Pantalla","en":"Screen"}'],
        1 => ['Logo.svg', '{}'],
        4 => ['Mapa.jpg', 'not json'],
        2 => ['Café.jpg', '{"en":"Coffee"}'],
        3 => ['Already.png', '{}'],
    ];

    foreach ($assets as $index => [$name, $alt]) {
        $connection->execute(
            "INSERT INTO {$table} (id, kind, mime, size, name, file, orientation, hash, alt, title, revision, created_by, updated_by, created_at, updated_at)"
            . " VALUES (:id, 'image', 'image/png', 1, :name, 'f', 1, 'h', :alt, '{}', 1, 'u', 'u', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            ['id' => sprintf('019a8b7c-0000-7000-8000-%012d', $index), 'name' => $name, 'alt' => $alt],
        );
    }

    $connection->addColumn('assets', 'search_text', 'TEXT NULL');
    $connection->execute("UPDATE {$table} SET search_text = 'kept' WHERE name = 'Already.png'");

    // Two assets a chunk: three chunks, and a cursor that must carry past the filled one.
    (new AddAssetSearchText(chunk: 2))->up($connection);

    expect(array_column($connection->fetchAll("SELECT search_text FROM {$table} ORDER BY id"), 'search_text'))->toBe([
        'logo.svg',
        "cafe.jpg\ncoffee",
        'kept',
        'mapa.jpg',
        "ecran.png\npantalla\nscreen",
    ]);
});
