<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\DatabaseConfig;
use Croon\Config\DatabaseDriver;
use Croon\Config\Environment;
use Croon\Config\InvalidConfig;
use Croon\Config\SchemaEditing;
use Croon\Config\UpdateConfig;
use Croon\Config\UpdateMode;
use Croon\Tests\Support\TemporaryInstallation;

it('writes a config.php that reads back the same settings', function (DatabaseConfig $database): void {
    $file = new ConfigFile(TemporaryInstallation::create()->config());
    $config = new Config('019a8b7c-0000-7000-8000-000000000000', Environment::Production, SchemaEditing::Open, 'secret', $database);

    $file->write($config);

    expect($file->read())->toEqual($config);
})->with([
    'SQLite' => [DatabaseConfig::sqlite()],
    'MySQL' => [new DatabaseConfig(DatabaseDriver::Mysql, 'site_', host: 'db', port: 3307, name: 'cms', user: 'u', password: "it's")],
]);

it('writes and reads back a license service of its own', function (): void {
    $file = new ConfigFile(TemporaryInstallation::create()->config());
    $config = new Config('019a8b7c-0000-7000-8000-000000000000', Environment::Development, SchemaEditing::Open, 'secret', DatabaseConfig::sqlite(), new UpdateConfig(licenses: 'http://localhost:8300'));

    $file->write($config);

    expect($file->read()->updates->licenses)->toBe('http://localhost:8300');
});

it('updates through the panel unless config.php says the deployment does, and keeps the setting when written again', function (): void {
    $file = new ConfigFile(TemporaryInstallation::create()->config());
    $config = new Config('019a8b7c-0000-7000-8000-000000000000', Environment::Production, SchemaEditing::Locked, 'secret', DatabaseConfig::sqlite());

    $file->write($config);
    expect($file->read()->updates->mode)->toBe(UpdateMode::Builtin);

    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig(mode: UpdateMode::Deployment)));
    expect($file->read()->updates->mode)->toBe(UpdateMode::Deployment);
});

it('redirects to HTTPS only when asked, and keeps the setting when written again', function (): void {
    $file = new ConfigFile(TemporaryInstallation::create()->config());
    $config = new Config('019a8b7c-0000-7000-8000-000000000000', Environment::Production, SchemaEditing::Open, 'secret', DatabaseConfig::sqlite());

    $file->write($config);
    expect($file->read()->httpsRedirect)->toBeFalse();

    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, httpsRedirect: true));
    expect($file->read()->httpsRedirect)->toBeTrue();
});

it('rejects a config.php with unknown values', function (string $contents): void {
    $path = TemporaryInstallation::create()->config();
    file_put_contents($path, $contents);

    (new ConfigFile($path))->read();
})->with([
    'not an array' => ['<?php return 1;'],
    'unknown environment' => ["<?php return ['installation_id' => 'x', 'environment' => 'live', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_']];"],
    'unknown schema editing' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'schema_editing' => 'ajar', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_']];"],
    'no database' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's'];"],
    'HTTPS redirect in quotes' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_'], 'https_redirect' => 'true'];"],
    'no table prefix' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'sqlite']];"],
    'license service not a URL' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_'], 'updates' => ['licenses' => 'licenses.example.com']];"],
    'unknown update mode' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_'], 'updates' => ['mode' => 'manual']];"],
    'update mode that is not a word' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_'], 'updates' => ['mode' => true]];"],
    'invalid port' => ["<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'mysql', 'prefix' => 'site_', 'name' => 'n', 'user' => 'u', 'port' => 'abc']];"],
])->throws(InvalidConfig::class);

it('accepts a port edited by hand as text', function (): void {
    $path = TemporaryInstallation::create()->config();
    file_put_contents($path, "<?php return ['installation_id' => 'x', 'environment' => 'staging', 'secret' => 's', 'database' => ['driver' => 'mysql', 'prefix' => 'site_', 'name' => 'n', 'user' => 'u', 'port' => '3307']];");

    expect((new ConfigFile($path))->read()->database->port)->toBe(3307);
});

it('reads the mode of older installations as their environment', function (string $mode, Environment $environment, SchemaEditing $editing): void {
    $path = TemporaryInstallation::create()->config();
    file_put_contents($path, "<?php return ['installation_id' => 'x', 'mode' => '{$mode}', 'secret' => 's', 'database' => ['driver' => 'sqlite', 'prefix' => 'site_']];");
    $config = (new ConfigFile($path))->read();

    expect($config->environment)->toBe($environment)
        ->and($config->schemaEditing)->toBe($editing);
})->with([
    ['development', Environment::Development, SchemaEditing::Open],
    ['production', Environment::Production, SchemaEditing::Locked],
]);
