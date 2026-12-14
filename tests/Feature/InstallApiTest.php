<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Config\ConfigFile;
use Croon\Config\DatabaseConfig;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Database\Connection;
use Croon\Tests\Support\TemporaryInstallation;
use Symfony\Component\HttpFoundation\Request;

/**
 * @param  array<string, mixed>  $overrides
 */
function installPayload(array $overrides = []): string
{
    return json_encode(array_replace_recursive([
        'environment' => 'production',
        'schemaEditing' => 'open',
        'database' => ['driver' => 'sqlite', 'prefix' => 'croon_'],
        'admin' => ['name' => 'Ada Lovelace', 'email' => 'Ada@Example.com', 'password' => 'correct horse battery'],
    ], $overrides), JSON_THROW_ON_ERROR);
}

describe('GET /api/install', function (): void {
    it('reports requirements, private paths, and form choices', function (): void {
        $paths = TemporaryInstallation::create();

        $body = body(request('GET', '/api/install', $paths->root));
        $requirements = is_array($body['requirements'] ?? null) ? $body['requirements'] : [];

        expect(array_column($requirements, 'id'))->toContain('php', 'database_driver', 'storage_writable', 'config_writable', 'dom')
            ->and($body['privatePaths'])->toContain([
                'path' => 'storage/exposure-probe.txt',
                'marker' => 'Croon exposure probe: this file must not be reachable from the web.',
            ])
            ->and($body['environments'])->toBe(['development', 'staging', 'production'])
            ->and($body['drivers'])->toContain('sqlite')
            ->and(is_file($paths->storage('exposure-probe.txt')))->toBeTrue();
    });

    it('probes that the media folder runs no PHP and serves no pages, and removes the probes once installed', function (): void {
        $paths = TemporaryInstallation::create();
        mkdir($paths->media());

        $body = body(request('GET', '/api/install', $paths->root));
        $php = (string) file_get_contents($paths->media('exposure-probe.php'));

        expect($body['privatePaths'])->toContain(
            ['path' => 'media/exposure-probe.php', 'marker' => 'Croon media probe: PHP ran.'],
            ['path' => 'media/exposure-probe.html', 'marker' => 'Croon media probe: HTML served.'],
        )
            // The PHP probe shows its marker only when it runs.
            ->and($php)->not->toContain('Croon media probe: PHP ran.')
            ->and(is_file($paths->media('exposure-probe.html')))->toBeTrue();

        request('POST', '/api/install', $paths->root, json: installPayload());

        expect(glob($paths->media('*')))->toBe([]);
    });

    it('is closed once installed', function (): void {
        $response = request('GET', '/api/install', TemporaryInstallation::create(installed: true)->root);

        expect($response->getStatusCode())->toBe(409);
    });
});

describe('POST /api/install', function (): void {
    it('installs Croon on SQLite', function (): void {
        $paths = TemporaryInstallation::create();
        request('GET', '/api/install', $paths->root);

        $response = request('POST', '/api/install', $paths->root, json: installPayload());

        expect($response->getStatusCode())->toBe(201)
            ->and(body($response))->toBe(['adminUrl' => '/admin/'])
            ->and(is_file($paths->storage('exposure-probe.txt')))->toBeFalse();

        $config = (new ConfigFile($paths->config()))->read();
        $user = Connection::open($config->database, $paths->root)
            ->fetchAll('SELECT email, name, role, password_hash FROM "croon_users"')[0] ?? [];

        expect($config->environment)->toBe(Environment::Production)
            ->and($config->schemaEditing)->toBe(SchemaEditing::Open)
            ->and($config->secret)->toHaveLength(64)
            ->and($user)->toMatchArray(['email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'role' => 'admin'])
            ->and(password_verify('correct horse battery', is_string($user['password_hash'] ?? null) ? $user['password_hash'] : ''))->toBeTrue();
    });

    it('records the address it was reached by as the panel\'s, for links in emails', function (): void {
        $paths = TemporaryInstallation::create();
        $application = new Application(testContainer($paths));
        $request = Request::create('https://cms.example.com/site/index.php/api/install', 'POST', server: ['SCRIPT_FILENAME' => $paths->root . '/index.php', 'SCRIPT_NAME' => '/site/index.php', 'PHP_SELF' => '/site/index.php'], content: installPayload());
        $request->headers->set('Content-Type', 'application/json');

        expect($application->handle($request)->getStatusCode())->toBe(201)
            ->and(testContainer($paths)->mailSettings()->get()->panelUrl)->toBe('https://cms.example.com/site');
    });

    it('cannot run twice', function (): void {
        $paths = TemporaryInstallation::create();
        request('POST', '/api/install', $paths->root, json: installPayload());

        expect(request('POST', '/api/install', $paths->root, json: installPayload())->getStatusCode())->toBe(409)
            ->and(request('POST', '/api/install', $paths->root, json: '{')->getStatusCode())->toBe(409);
    });

    it('waits for an installation that is already running', function (): void {
        $paths = TemporaryInstallation::create();
        $lock = fopen($paths->storage('install.lock'), 'c');
        expect($lock !== false && flock($lock, LOCK_EX))->toBeTrue();

        $response = request('POST', '/api/install', $paths->root, json: installPayload());

        expect($response->getStatusCode())->toBe(503)
            ->and(is_file($paths->config()))->toBeFalse();
    });

    it('reports a database that cannot be opened', function (): void {
        $paths = TemporaryInstallation::create();
        mkdir($paths->storage('database.sqlite'));

        $response = request('POST', '/api/install', $paths->root, json: installPayload());

        expect(body($response)['errors'] ?? null)->toBe(['database' => 'connection_failed']);
    });

    it('stops when the server does not meet the requirements', function (): void {
        $paths = TemporaryInstallation::create();
        chmod($paths->storage(), 0o555);

        $response = request('POST', '/api/install', $paths->root, json: installPayload());
        chmod($paths->storage(), 0o755);

        expect(body($response)['errors'] ?? null)->toBe(['requirements' => 'not_met']);
    });

    it('reports every invalid field', function (): void {
        $paths = TemporaryInstallation::create();

        $response = request('POST', '/api/install', $paths->root, json: installPayload([
            'environment' => 'live',
            'database' => ['prefix' => 'Bad-Prefix'],
            'admin' => ['name' => ' ', 'email' => 'nope', 'password' => 'short'],
        ]));

        expect($response->getStatusCode())->toBe(422)
            ->and(body($response)['errors'] ?? null)->toBe([
                'environment' => 'invalid',
                'database.prefix' => 'invalid',
                'admin.name' => 'required',
                'admin.email' => 'invalid',
                'admin.password' => 'too_short',
            ])
            ->and(is_file($paths->config()))->toBeFalse();
    });

    it('requires MySQL connection details', function (): void {
        $response = request('POST', '/api/install', TemporaryInstallation::create()->root, json: installPayload([
            'database' => ['driver' => 'mysql'],
        ]));

        expect(body($response)['errors'] ?? [])->toMatchArray(
            extension_loaded('pdo_mysql')
                ? ['database.host' => 'required', 'database.name' => 'required', 'database.user' => 'required']
                : ['database.driver' => 'unavailable'],
        );
    });

    it('refuses a database that already holds an installation', function (): void {
        $first = TemporaryInstallation::create();
        request('POST', '/api/install', $first->root, json: installPayload());
        $second = TemporaryInstallation::create();
        copy($first->storage('database.sqlite'), $second->storage('database.sqlite'));

        $response = request('POST', '/api/install', $second->root, json: installPayload());

        expect(body($response)['errors'] ?? null)->toBe(['database.prefix' => 'already_used'])
            ->and(is_file($second->config()))->toBeFalse();
    });

    it('leaves the tables of an installation under the prefix untouched when it refuses', function (): void {
        $first = TemporaryInstallation::create();
        request('POST', '/api/install', $first->root, json: installPayload());
        $second = TemporaryInstallation::create();
        copy($first->storage('database.sqlite'), $second->storage('database.sqlite'));
        $database = Connection::open(DatabaseConfig::sqlite(), $second->root);
        // An older release: a migration this copy has not recorded yet would run if the installer migrated first.
        $database->execute('DELETE FROM croon_migrations WHERE id = (SELECT MAX(id) FROM croon_migrations)');
        $schema = static fn(): array => $database->fetchAll('SELECT name, sql FROM sqlite_master ORDER BY name');
        $migrations = static fn(): array => $database->fetchAll('SELECT id FROM croon_migrations ORDER BY id');
        $before = [$schema(), $migrations()];

        $response = request('POST', '/api/install', $second->root, json: installPayload());

        expect(body($response)['errors'] ?? null)->toBe(['database.prefix' => 'already_used'])
            ->and([$schema(), $migrations()])->toBe($before);
    });

    it('resumes an interrupted installation that left its tables but no administrator', function (): void {
        $paths = TemporaryInstallation::create();
        request('POST', '/api/install', $paths->root, json: installPayload());
        unlink($paths->config());
        Connection::open(DatabaseConfig::sqlite(), $paths->root)
            ->execute('DELETE FROM croon_users');

        $response = request('POST', '/api/install', $paths->root, json: installPayload());

        expect($response->getStatusCode())->toBe(201)
            ->and(is_file($paths->config()))->toBeTrue();
    });

    it('only accepts a JSON object body', function (?string $contentType, string $body, int $status): void {
        $request = Request::create('/api/install', 'POST', content: $body);

        if ($contentType !== null) {
            $request->headers->set('Content-Type', $contentType);
        }

        $response = (new Application(TemporaryInstallation::create()->root))->handle($request);

        expect($response->getStatusCode())->toBe($status);
    })->with([
        'form post' => ['application/x-www-form-urlencoded', 'environment=production', 415],
        'broken JSON' => ['application/json', '{', 400],
        'empty JSON object' => ['application/json', '{}', 422],
        'JSON list' => ['application/json', '[1]', 400],
        'JSON scalar' => ['application/json', '"x"', 400],
    ]);
});
