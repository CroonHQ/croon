<?php

declare(strict_types=1);

use Croon\Config\DatabaseDriver;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Install\InstallRequest;
use Croon\Validation\ValidationFailed;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, string>
 */
function installErrors(array $overrides): array
{
    try {
        InstallRequest::fromArray(array_replace_recursive([
            'environment' => 'development',
            'database' => ['driver' => 'sqlite'],
            'admin' => ['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'correct horse battery'],
        ], $overrides));
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

it('opens the structure in development and locks it elsewhere unless asked', function (string $environment, ?string $editing, SchemaEditing $expected): void {
    $input = [
        'environment' => $environment,
        'database' => ['driver' => 'sqlite'],
        'admin' => ['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'correct horse battery'],
    ];

    if ($editing !== null) {
        $input['schemaEditing'] = $editing;
    }

    $request = InstallRequest::fromArray($input);

    expect($request->environment)->toBe(Environment::from($environment))
        ->and($request->schemaEditing)->toBe($expected);
})->with([
    ['development', null, SchemaEditing::Open],
    ['production', null, SchemaEditing::Locked],
    ['production', 'open', SchemaEditing::Open],
    ['development', 'locked', SchemaEditing::Locked],
]);

it('refuses an unknown environment or schema editing value', function (): void {
    expect(installErrors(['environment' => 'live']))->toBe(['environment' => 'invalid'])
        ->and(installErrors(['schemaEditing' => 'ajar']))->toBe(['schemaEditing' => 'invalid']);
});

it('trims text and applies the default table prefix', function (): void {
    $request = InstallRequest::fromArray([
        'environment' => 'development',
        'database' => ['driver' => 'sqlite', 'prefix' => ''],
        'admin' => ['name' => '  Ada  ', 'email' => ' ada@example.com ', 'password' => ' correct horse battery '],
    ]);

    expect($request->database->prefix)->toBe('croon_')
        ->and($request->adminName)->toBe('Ada')
        ->and($request->adminEmail)->toBe('ada@example.com')
        ->and($request->adminPassword)->toBe(' correct horse battery ');
});

it('limits text to what the database columns hold', function (): void {
    expect(installErrors(['admin' => [
        'name' => str_repeat('a', 192),
        'email' => str_repeat('a', 180) . '@example.com',
    ]]))->toBe(['admin.name' => 'too_long', 'admin.email' => 'too_long']);
});

it('rejects passwords bcrypt cannot hash in full', function (string $password, string $error): void {
    expect(installErrors(['admin' => ['password' => $password]]))->toBe(['admin.password' => $error]);
})->with([
    'NUL byte' => ["correct horse\0battery", 'invalid'],
    'over 72 bytes' => [str_repeat('é', 37), 'too_long'],
]);

it('validates MySQL connection details', function (): void {
    expect(installErrors(['database' => [
        'driver' => 'mysql',
        'host' => 'db;unix_socket=/tmp/x',
        'port' => 'abc',
        'name' => 'cms;charset=latin1',
        'user' => 'cms',
    ]]))->toBe(['database.host' => 'invalid', 'database.name' => 'invalid', 'database.port' => 'invalid']);
})->skip(! DatabaseDriver::Mysql->isAvailable(), 'pdo_mysql is not installed');

it('accepts a MySQL port sent as text', function (): void {
    $request = InstallRequest::fromArray([
        'environment' => 'production',
        'database' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3307', 'name' => 'cms', 'user' => 'cms'],
        'admin' => ['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'correct horse battery'],
    ]);

    expect($request->database->port)->toBe(3307);
})->skip(! DatabaseDriver::Mysql->isAvailable(), 'pdo_mysql is not installed');
