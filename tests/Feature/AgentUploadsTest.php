<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Container;
use Croon\Media\Download;
use Croon\Media\RemoteFiles;
use Croon\Paths;
use Croon\Support\Clock;
use Croon\Support\SystemClock;
use Croon\Tests\Support\FakeFileDownloader;
use Croon\Tests\Support\FakeHostResolver;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** A video as large as the one an agent could not upload: 3.1 MB, two chunks. */
const AGENT_VIDEO_BYTES = 3_100_000;

/**
 * An installation with an admin, signed in, and an API token of `$role`
 * for an agent.
 *
 * @return array{Paths, string, string} the installation, the token's secret, and the admin's session
 */
function agentInstallation(string $role = 'developer', bool $readOnly = false): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $token = operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => $role, 'readOnly' => $readOnly]);

    return [$paths, jsonText($token, 'secret'), $session];
}

/**
 * The services of one request whose downloads and host names never leave
 * the test: `files.example.com` and `cdn.example.com` are public,
 * `intranet.example.com` and `localhost` are not.
 */
function agentContainer(Paths $paths, FakeFileDownloader $downloader, Clock $clock = new SystemClock()): Container
{
    $resolver = new FakeHostResolver([
        'files.example.com' => ['93.184.215.14'],
        'cdn.example.com' => ['93.184.215.15'],
        'intranet.example.com' => ['10.0.0.5'],
        'localhost' => ['127.0.0.1'],
    ]);

    return new Container($paths, $clock, hostResolver: $resolver, downloader: $downloader, packages: testContainerPackages());
}

/**
 * Calls a tool of the MCP endpoint, the only way in an agent has, and
 * returns the response: the operation's answer is under
 * `result.structuredContent`.
 *
 * @param  array<string, mixed>  $arguments
 */
function agentCall(Paths|Container $installation, string $secret, string $tool, array $arguments = []): Response
{
    $request = Request::create('/api/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'], content: json_encode(
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]],
        JSON_THROW_ON_ERROR,
    ));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application($installation instanceof Container ? $installation : $installation->root))->handle($request);
}

/**
 * A request about one upload with nothing but its ticket, as a shell
 * sends it: a chunk with `$bytes`, or the request of `$method` without.
 */
function ticketRequest(Paths|Container $installation, string $url, string $ticket, string $method = 'POST', ?int $offset = null, string $bytes = ''): Response
{
    $file = (string) tempnam(sys_get_temp_dir(), 'chunk');
    file_put_contents($file, $bytes);

    try {
        $request = Request::create(
            (string) parse_url($url, PHP_URL_PATH),
            $method,
            $offset === null ? [] : ['offset' => (string) $offset],
            files: $offset === null ? [] : ['chunk' => new UploadedFile($file, 'blob', 'application/octet-stream', test: true)],
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $ticket],
        );

        return (new Application($installation instanceof Container ? $installation : $installation->root))->handle($request);
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
}

/**
 * An MP4 of `$bytes` bytes, as its content says.
 */
function agentVideo(int $bytes = AGENT_VIDEO_BYTES): string
{
    return str_pad("\0\0\0\x18ftypisom\0\0\0\0isommp41", $bytes, "\0");
}

/**
 * What the operation log says of the calls of `$operation`: outcome,
 * error, and input, newest first.
 *
 * @return list<array{mixed, mixed, mixed}>
 */
function agentLog(Paths $paths, string $session, string $operation): array
{
    $entries = json(operation($paths, $session, 'operations.list'), 'entries');
    $logged = [];

    foreach (is_array($entries) ? $entries : [] as $entry) {
        if (is_array($entry) && ($entry['operation'] ?? null) === $operation) {
            $logged[] = [$entry['outcome'] ?? null, $entry['error'] ?? null, $entry['input'] ?? null];
        }
    }

    return $logged;
}

it('lets an agent upload files with a ticket and no token, and add them to the library', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $video = agentVideo();
    $poster = MediaFiles::webp(1280, 720);
    $assets = [];

    foreach (['hero.mp4' => $video, 'hero-poster.webp' => $poster] as $name => $bytes) {
        $started = agentCall($paths, $secret, 'uploads.start', ['name' => $name, 'size' => strlen($bytes)]);
        $url = jsonText($started, 'result.structuredContent.url');
        $ticket = jsonText($started, 'result.structuredContent.ticket');
        $id = jsonText($started, 'result.structuredContent.upload.id');
        $chunkBytes = json($started, 'result.structuredContent.chunkBytes');
        $chunkBytes = is_int($chunkBytes) && $chunkBytes > 0 ? $chunkBytes : throw new LogicException('No chunk size: ' . $started->getContent());

        expect($url)->toBe("http://localhost/api/admin/uploads/{$id}")
            ->and($ticket)->toStartWith('cru_')
            ->and(json($started, 'result.structuredContent.expiresAt'))->toBeString()
            ->and($chunkBytes)->toBeLessThan(AGENT_VIDEO_BYTES);

        foreach (str_split($bytes, $chunkBytes) as $index => $chunk) {
            $sent = ticketRequest($paths, $url, $ticket, offset: $index * $chunkBytes, bytes: $chunk);

            expect($sent->getStatusCode())->toBe(200, (string) $sent->getContent());
        }

        expect(json(ticketRequest($paths, $url, $ticket, 'GET'), 'upload.received'))->toBe(strlen($bytes));

        $created = agentCall($paths, $secret, 'assets.create', ['upload' => $id]);
        $assets[$name] = json($created, 'result.structuredContent.asset');

        expect(json($created, 'result.isError'))->toBeFalse((string) $created->getContent());
    }

    expect($assets['hero.mp4'])->toMatchArray(['kind' => 'video', 'mime' => 'video/mp4', 'name' => 'hero.mp4', 'size' => AGENT_VIDEO_BYTES])
        ->and($assets['hero-poster.webp'])->toMatchArray(['kind' => 'image', 'mime' => 'image/webp', 'width' => 1280, 'height' => 720])
        ->and(json(operation($paths, $session, 'assets.list'), 'total'))->toBe(2)
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([])
        // Starting an upload is logged, as the operation that uses it is; its chunks are not.
        ->and(agentLog($paths, $session, 'uploads.start'))->toBe([
            ['succeeded', null, ['name' => 'hero-poster.webp', 'size' => strlen($poster)]],
            ['succeeded', null, ['name' => 'hero.mp4', 'size' => AGENT_VIDEO_BYTES]],
        ]);
});

it('keeps a ticket to its upload, its hour, and what its actor may still do', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $clock = new FrozenClock(new DateTimeImmutable('now'));
    $container = static fn(): Container => agentContainer($paths, new FakeFileDownloader(), $clock);
    $first = agentCall($container(), $secret, 'uploads.start', ['name' => 'a.txt', 'size' => 10]);
    $second = agentCall($container(), $secret, 'uploads.start', ['name' => 'b.txt', 'size' => 10]);
    $url = jsonText($first, 'result.structuredContent.url');
    $ticket = jsonText($first, 'result.structuredContent.ticket');
    $otherUrl = jsonText($second, 'result.structuredContent.url');

    $accepted = ticketRequest($container(), $url, $ticket, offset: 0, bytes: 'hello');
    $otherUpload = ticketRequest($container(), $otherUrl, $ticket, offset: 0, bytes: 'hello');
    $altered = ticketRequest($container(), $url, substr($ticket, 0, -2) . 'xx', 'GET');
    $starting = Request::create('/api/admin/uploads', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $ticket], content: '{"name": "c.txt", "size": 10}');
    $starting->headers->set('Content-Type', 'application/json');
    $asOperation = request('POST', '/api/admin/assets.list', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $ticket], json: '{}');
    $asAgent = agentCall($paths, $ticket, 'assets.list');

    expect($accepted->getStatusCode())->toBe(200)
        ->and(json($accepted, 'upload.received'))->toBe(5)
        ->and($otherUpload->getStatusCode())->toBe(401)
        ->and($altered->getStatusCode())->toBe(401)
        ->and((new Application($container()))->handle($starting)->getStatusCode())->toBe(401)
        // A ticket is no token: it runs no operation and calls no tool.
        ->and($asOperation->getStatusCode())->toBe(401)
        ->and($asAgent->getStatusCode())->toBe(401);

    $clock->advance('PT59M');
    $inTime = ticketRequest($container(), $url, $ticket, 'GET');
    $clock->advance('PT1M');
    $lapsed = ticketRequest($container(), $url, $ticket, 'GET');

    expect($inTime->getStatusCode())->toBe(200)
        ->and($lapsed->getStatusCode())->toBe(401);

    // A fresh ticket follows what its token may do now, and stops with it.
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Media', 'permissions' => ['content.manage', 'media.manage', 'schema.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $token = operation($paths, $session, 'tokens.create', ['name' => 'Media agent', 'role' => $role, 'readOnly' => false]);
    $third = agentCall($paths, jsonText($token, 'secret'), 'uploads.start', ['name' => 'c.txt', 'size' => 10]);
    $thirdUrl = jsonText($third, 'result.structuredContent.url');
    $thirdTicket = jsonText($third, 'result.structuredContent.ticket');
    operation($paths, $session, 'roles.update', ['id' => $role, 'name' => 'Media', 'permissions' => ['content.manage', 'schema.manage'], 'scope' => ['models' => null, 'locales' => null]]);
    $withoutMedia = ticketRequest($paths, $thirdUrl, $thirdTicket, 'GET');
    operation($paths, $session, 'tokens.revoke', ['id' => jsonText($token, 'token.id')]);

    expect($withoutMedia->getStatusCode())->toBe(403)
        ->and(json($withoutMedia, 'reason'))->toBe('forbidden')
        ->and(ticketRequest($paths, $thirdUrl, $thirdTicket, 'GET')->getStatusCode())->toBe(401);
});

it('starts an upload only for those who may change the library, within the limits of the endpoint', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 1]);
    $readOnly = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Reader', 'role' => 'developer', 'readOnly' => true]), 'secret');
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Writers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $writer = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Writer', 'role' => $role, 'readOnly' => false]), 'secret');

    $refusedReadOnly = agentCall($paths, $readOnly, 'uploads.start', ['name' => 'a.png', 'size' => 10]);
    $refusedRole = agentCall($paths, $writer, 'uploads.start', ['name' => 'a.png', 'size' => 10]);
    $empty = agentCall($paths, $secret, 'uploads.start');
    $mistyped = agentCall($paths, $secret, 'uploads.start', ['name' => 7, 'size' => '10']);
    $tooLarge = agentCall($paths, $secret, 'uploads.start', ['name' => 'big.mp4', 'size' => 1_048_577]);
    $pendingLimit = [];

    foreach ([1, 2, 3] as $index) {
        $pendingLimit[] = json(agentCall($paths, $secret, 'uploads.start', ['name' => "{$index}.mp4", 'size' => 1_000_000]), 'result.structuredContent.errors');
    }

    foreach ([4, 5, 6, 7] as $index) {
        $tooMany = agentCall($paths, $secret, 'uploads.start', ['name' => "{$index}.txt", 'size' => 1]);
    }

    expect(json($refusedReadOnly, 'result.isError'))->toBeTrue()
        ->and(json($refusedReadOnly, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'read_only'])
        ->and(json($refusedRole, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'forbidden'])
        ->and(json($empty, 'result.structuredContent.errors'))->toBe(['name' => 'required', 'size' => 'required'])
        ->and(json($mistyped, 'result.structuredContent.errors'))->toBe(['name' => 'invalid', 'size' => 'invalid'])
        ->and(json($tooLarge, 'result.structuredContent.errors'))->toBe(['size' => 'too_large'])
        // Twice the largest upload may wait at once, and five uploads.
        ->and($pendingLimit)->toBe([null, null, ['size' => 'pending_limit']])
        ->and(json($tooMany, 'result.structuredContent.errors'))->toBe(['upload' => 'too_many'])
        ->and(array_column(agentLog($paths, $session, 'uploads.start'), 1))->toContain('read_only', 'forbidden', 'invalid_input');
});

it('adds the file at a public address to the library, following checked redirects', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $downloader = new FakeFileDownloader([
        'https://files.example.com/media/Hero%20v%C3%ADdeo.mp4?key=s3cret' => new Download(302, 'https://cdn.example.com/blob/41'),
        'https://cdn.example.com/blob/41' => agentVideo(),
        'https://files.example.com/poster' => MediaFiles::webp(1280, 720),
    ]);
    $folder = jsonText(operation($paths, $session, 'assetFolders.create', ['name' => 'Home']), 'folder.id');
    operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 4]);

    $video = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['url' => 'https://files.example.com/media/Hero%20v%C3%ADdeo.mp4?key=s3cret']);
    $poster = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['url' => 'https://files.example.com/poster', 'name' => 'Hero poster', 'folder' => $folder]);
    $again = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['url' => 'https://files.example.com/poster']);
    $kept = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['url' => 'https://files.example.com/poster', 'allowDuplicate' => true]);

    expect(json($video, 'result.isError'))->toBeFalse((string) $video->getContent())
        ->and(json($video, 'result.structuredContent.asset'))->toMatchArray(['kind' => 'video', 'mime' => 'video/mp4', 'name' => 'Hero vídeo.mp4', 'file' => 'hero-video.mp4', 'size' => AGENT_VIDEO_BYTES])
        ->and(json($poster, 'result.structuredContent.asset'))->toMatchArray(['kind' => 'image', 'mime' => 'image/webp', 'name' => 'Hero poster', 'file' => 'hero-poster.webp', 'folder' => $folder])
        ->and(json($again, 'result.structuredContent'))->toMatchArray(['status' => 409, 'reason' => 'duplicate', 'assetId' => json($poster, 'result.structuredContent.asset.id')])
        ->and(json($kept, 'result.structuredContent.asset.name'))->toBe('poster')
        // Each hop goes to the address its host was checked at, within the project's limit.
        ->and(array_map(static fn(array $request): array => [$request['url'], $request['address'], $request['maxBytes']], array_slice($downloader->requests, 0, 2)))->toBe([
            ['https://files.example.com/media/Hero%20v%C3%ADdeo.mp4?key=s3cret', '93.184.215.14', 4 * 1_048_576],
            ['https://cdn.example.com/blob/41', '93.184.215.15', 4 * 1_048_576],
        ])
        ->and($downloader->requests[0]['timeout'])->toBeLessThanOrEqual(RemoteFiles::TIMEOUT_SECONDS)
        // Nothing of a download stays, used or refused.
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([])
        // The log keeps the address without the key in its query.
        ->and(agentLog($paths, $session, 'assets.createFromUrl'))->toBe([
            ['succeeded', null, ['url' => 'https://files.example.com/poster', 'allowDuplicate' => true]],
            ['rejected', 'duplicate', ['url' => 'https://files.example.com/poster']],
            ['succeeded', null, ['url' => 'https://files.example.com/poster', 'name' => 'Hero poster', 'folder' => $folder]],
            ['succeeded', null, ['url' => 'https://files.example.com/media/Hero%20v%C3%ADdeo.mp4']],
        ]);
});

it('refuses addresses it may not call and files it would not take', function (string $url, string $error): void {
    [$paths, $secret, $session] = agentInstallation();
    operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 1]);
    $downloader = new FakeFileDownloader([
        'https://files.example.com/inside' => new Download(302, 'https://intranet.example.com/secret.png'),
        'https://files.example.com/plain' => new Download(301, 'http://files.example.com/plain'),
        'https://files.example.com/loop' => new Download(302, 'https://files.example.com/loop'),
        'https://files.example.com/slow' => new Download(null, error: 'timeout'),
        'https://files.example.com/down' => new Download(null, error: 'unreachable'),
        'https://files.example.com/gone' => 404,
        'https://files.example.com/empty' => '',
        'https://files.example.com/big.mp4' => agentVideo(1_048_577),
        'https://files.example.com/page.php' => '<!doctype html><html><body><script>alert(1)</script></body></html>',
    ]);
    $response = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['url' => $url]);

    expect(json($response, 'result.isError'))->toBeTrue()
        ->and(json($response, 'result.structuredContent.errors'))->toBe(['url' => $error])
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([]);

    // Credentials in an address never reach the log, even of a refused call.
    if ($error === 'credentials') {
        expect(agentLog($paths, $session, 'assets.createFromUrl'))->toBe([['rejected', 'invalid_input', ['url' => 'https://files.example.com/a.png']]]);
    }

    // What may not be called is never asked for.
    if (in_array($error, ['invalid', 'https_required', 'credentials', 'unresolvable', 'private_network'], true) && ! str_contains($url, 'files.example.com')) {
        expect($downloader->requests)->toBe([]);
    }
})->with([
    'no address' => ['files.example.com/a.png', 'invalid'],
    'another scheme' => ['ftp://files.example.com/a.png', 'invalid'],
    'plain HTTP' => ['http://files.example.com/a.png', 'https_required'],
    'this machine' => ['http://localhost/a.png', 'private_network'],
    'credentials' => ['https://ada:secret@files.example.com/a.png', 'credentials'],
    'unknown host' => ['https://nowhere.example.com/a.png', 'unresolvable'],
    'private network' => ['https://intranet.example.com/a.png', 'private_network'],
    'private address' => ['https://169.254.169.254/latest/meta-data', 'private_network'],
    'redirect to a private network' => ['https://files.example.com/inside', 'private_network'],
    'redirect to plain HTTP' => ['https://files.example.com/plain', 'https_required'],
    'redirects without end' => ['https://files.example.com/loop', 'too_many_redirects'],
    'timeout' => ['https://files.example.com/slow', 'timeout'],
    'no answer' => ['https://files.example.com/down', 'unreachable'],
    'not found' => ['https://files.example.com/gone', 'unavailable'],
    'empty file' => ['https://files.example.com/empty', 'empty'],
    'larger than the project takes' => ['https://files.example.com/big.mp4', 'too_large'],
    'a type the library refuses' => ['https://files.example.com/page.php', 'unsupported_type'],
]);

it('downloads only for those who may change the library, and marks samples in development only', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $downloader = new FakeFileDownloader(['https://files.example.com/a.png' => MediaFiles::png()]);
    $readOnly = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Reader', 'role' => 'developer', 'readOnly' => true]), 'secret');
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Writers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $writer = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Writer', 'role' => $role, 'readOnly' => false]), 'secret');
    $input = ['url' => 'https://files.example.com/a.png'];

    $refusedReadOnly = agentCall(agentContainer($paths, $downloader), $readOnly, 'assets.createFromUrl', $input);
    $refusedRole = agentCall(agentContainer($paths, $downloader), $writer, 'assets.createFromUrl', $input);
    $invalid = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', ['name' => 7, 'folder' => 'home', 'sample' => 'yes']);
    $sample = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', $input + ['sample' => true]);

    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, Environment::Production, $config->schemaEditing, $config->secret, $config->database));
    $elsewhere = agentCall(agentContainer($paths, $downloader), $secret, 'assets.createFromUrl', $input + ['sample' => true, 'allowDuplicate' => true]);

    expect(json($refusedReadOnly, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'read_only'])
        ->and(json($refusedRole, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'forbidden'])
        ->and(json($invalid, 'result.structuredContent.errors'))->toBe(['url' => 'required', 'name' => 'invalid', 'sample' => 'invalid', 'folder' => 'invalid'])
        ->and(json($sample, 'result.structuredContent.asset.sample'))->toBeTrue()
        ->and(json($elsewhere, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'development_only'])
        // Only the call that was allowed reached the network.
        ->and(count($downloader->requests))->toBe(1);
});

/**
 * A `doc` model with a translated `title` and a long `body`, made by the
 * admin of an agent installation.
 */
function agentDocModel(Paths $paths, string $session): string
{
    $model = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'doc', 'kind' => 'collection', 'label' => 'Docs']), 'model.id');
    operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'localized' => true]);
    operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'localized' => true]);
    operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'order', 'type' => 'number', 'label' => 'Order']);

    return $model;
}

/**
 * Uploads `$json` as record values, as an agent does from a shell, and
 * returns the upload's ID; `$bytes` sends only that many of them.
 */
function agentValuesUpload(Paths $paths, string $secret, string $json, ?int $bytes = null): string
{
    $started = agentCall($paths, $secret, 'uploads.start', ['name' => 'values.json', 'size' => strlen($json), 'purpose' => 'values']);
    $sent = ticketRequest($paths, jsonText($started, 'result.structuredContent.url'), jsonText($started, 'result.structuredContent.ticket'), offset: 0, bytes: substr($json, 0, $bytes ?? strlen($json)));

    expect($sent->getStatusCode())->toBe(200, (string) $sent->getContent());

    return jsonText($started, 'result.structuredContent.upload.id');
}

it('saves values an agent uploaded as a file, exactly as they were written', function (): void {
    [$paths, $session] = (static fn(array $installation): array => [$installation[0], $installation[2]])(agentInstallation());
    $model = agentDocModel($paths, $session);
    // A role that writes content and has no say over the media library.
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Writers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $secret = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Translator', 'role' => $role]), 'secret');
    $body = "# Guide\n\nCroon\u{00A0}installs\u{202F}: `C:\\\\croon` and \"quotes\".";
    $values = json_encode(['title' => ['en' => 'Guide'], 'body' => ['en' => $body], 'order' => 2.0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

    $created = agentCall($paths, $secret, 'records.create', ['modelId' => $model, 'valuesUpload' => agentValuesUpload($paths, $secret, $values), 'response' => 'summary']);
    $id = jsonText($created, 'result.structuredContent.record.id');
    $updated = agentCall($paths, $secret, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'valuesUpload' => agentValuesUpload($paths, $secret, '{"title": {"en": "The guide"}}'), 'response' => 'summary']);
    $draft = json(operation($paths, $session, 'records.get', ['id' => $id]), 'record.draft');

    expect(json($created, 'result.isError'))->toBeFalse((string) $created->getContent())
        ->and(json($created, 'result.structuredContent.changed'))->toBe(['title.en', 'body.en', 'order'])
        ->and(json($updated, 'result.structuredContent.changed'))->toBe(['title.en'])
        ->and($draft)->toBe(['title' => ['en' => 'The guide'], 'body' => ['en' => $body], 'order' => 2])
        // An upload is read once, and the log names it.
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([])
        ->and(agentLog($paths, $session, 'records.update')[0][0])->toBe('succeeded')
        ->and(array_keys((array) agentLog($paths, $session, 'records.update')[0][2]))->toBe(['id', 'version', 'valuesUpload', 'response']);
});

it('checks uploaded values as values sent inline, and refuses uploads that are not values of the actor', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $model = agentDocModel($paths, $session);
    $id = jsonText(operation($paths, $session, 'records.create', ['modelId' => $model, 'values' => ['order' => 1]]), 'record.id');
    $update = static fn(array $input): mixed => json(agentCall($paths, $secret, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id)] + array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY)), 'result.structuredContent.errors');
    $media = jsonText(agentCall($paths, $secret, 'uploads.start', ['name' => 'a.txt', 'size' => 2]), 'result.structuredContent.upload.id');
    $adminUpload = jsonText(request('POST', '/api/admin/uploads', $paths->root, cookies: ['croon_session' => $session], json: '{"name": "v.json", "size": 2, "purpose": "values"}'), 'upload.id');

    expect($update(['valuesUpload' => agentValuesUpload($paths, $secret, '{"order": "two", "colour": 1}')]))->toBe(['colour' => 'unknown', 'order' => 'invalid'])
        ->and($update(['valuesUpload' => agentValuesUpload($paths, $secret, '["order"]')]))->toBe(['valuesUpload' => 'invalid'])
        ->and($update(['valuesUpload' => agentValuesUpload($paths, $secret, '{"order": 3')]))->toBe(['valuesUpload' => 'invalid'])
        ->and($update(['valuesUpload' => agentValuesUpload($paths, $secret, '{"order": 3}', 5)]))->toBe(['valuesUpload' => 'incomplete'])
        ->and($update(['valuesUpload' => $media]))->toBe(['valuesUpload' => 'not_found'])
        ->and($update(['valuesUpload' => $adminUpload]))->toBe(['valuesUpload' => 'not_found'])
        ->and($update(['valuesUpload' => str_repeat('a', 32)]))->toBe(['valuesUpload' => 'not_found'])
        ->and($update(['valuesUpload' => 'x']))->toBe(['valuesUpload' => 'invalid'])
        ->and($update(['values' => ['order' => 2], 'valuesUpload' => str_repeat('a', 32)]))->toBe(['values' => 'exclusive'])
        ->and($update([]))->toBe(['values' => 'required'])
        ->and(json(operation($paths, $session, 'records.get', ['id' => $id]), 'record.draft.order'))->toBe(1);
});

it('starts an upload of values for those who write content, within its own limit', function (): void {
    [$paths, $secret, $session] = agentInstallation();
    $noter = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Notes', 'permissions' => ['project.note'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $withoutContent = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Notes', 'role' => $noter]), 'secret');
    $start = static fn(string $secret, array $input): Response => agentCall($paths, $secret, 'uploads.start', array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY) + ['name' => 'values.json', 'size' => 10]);

    $started = $start($secret, ['purpose' => 'values']);
    $ticket = jsonText($started, 'result.structuredContent.ticket');

    expect(json($started, 'result.structuredContent.upload.id'))->toBeString()
        ->and(json($start($withoutContent, ['purpose' => 'values']), 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'forbidden'])
        ->and(json($start($secret, ['purpose' => 'package']), 'result.structuredContent.errors'))->toBe(['purpose' => 'invalid'])
        ->and(json($start($secret, ['purpose' => 'values', 'size' => 8_388_609]), 'result.structuredContent.errors'))->toBe(['size' => 'too_large'])
        // Its ticket reaches it, as it reaches a file for the media library.
        ->and(ticketRequest($paths, jsonText($started, 'result.structuredContent.url'), $ticket, 'GET')->getStatusCode())->toBe(200);
});

it('keeps an upload of values to those who still write content', function (): void {
    [$paths, , $session] = agentInstallation();
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Writers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $secret = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Writer', 'role' => $role]), 'secret');
    $started = agentCall($paths, $secret, 'uploads.start', ['name' => 'values.json', 'size' => 2, 'purpose' => 'values']);
    $url = jsonText($started, 'result.structuredContent.url');
    $ticket = jsonText($started, 'result.structuredContent.ticket');
    $media = agentCall($paths, $secret, 'uploads.start', ['name' => 'a.png', 'size' => 2]);

    operation($paths, $session, 'roles.update', ['id' => $role, 'name' => 'Writers', 'permissions' => ['project.note'], 'scope' => ['models' => null, 'locales' => null]]);
    $refused = ticketRequest($paths, $url, $ticket, offset: 0, bytes: '{}');

    expect(json($media, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'forbidden'])
        ->and($refused->getStatusCode())->toBe(403)
        ->and(json($refused, 'reason'))->toBe('forbidden');
});
