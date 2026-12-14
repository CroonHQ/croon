<?php

declare(strict_types=1);

use Croon\Tests\Support\TemporaryInstallation;

/**
 * Runs `php serve.php` with the arguments until `$during` ends (or it stops
 * by itself, without one), and answers its exit code and what it printed.
 *
 * @param  list<string>  $arguments
 * @param  (Closure(): void)|null  $during
 * @return array{int, string}
 */
function serveCroon(string $root, array $arguments, ?Closure $during = null): array
{
    $log = $root . '/serve.log';
    $process = proc_open([PHP_BINARY, $root . '/serve.php', ...$arguments], [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes);

    if ($process === false) {
        throw new RuntimeException('serve.php did not start.');
    }

    try {
        if ($during !== null) {
            $during();
        }
    } finally {
        if ($during !== null) {
            // The server it started, as Ctrl+C stops both.
            exec('pkill -P ' . proc_get_status($process)['pid']);
        }

        $code = proc_close($process);
    }

    return [$code, (string) file_get_contents($log)];
}

/** A port nothing listens on. */
function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');

    if ($socket === false) {
        throw new RuntimeException('No port is free.');
    }

    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/** What the server answers at `$path`, waiting for it to start. */
function servedBody(int $port, string $path): string
{
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $request = curl_init('http://127.0.0.1:' . $port . $path);
        curl_setopt($request, CURLOPT_RETURNTRANSFER, true);
        $body = curl_exec($request);

        if (is_string($body)) {
            return $body;
        }

        usleep(50_000);
    }

    throw new RuntimeException(sprintf('Nothing answered at %s.', $path));
}

/**
 * A folder with serve.php, a front controller that names itself, and files
 * of every kind the router decides on.
 */
function servedFolder(): string
{
    $root = TemporaryInstallation::create()->root;
    copy(dirname(__DIR__, 2) . '/serve.php', $root . '/serve.php');

    $files = [
        'index.php' => '<?php echo "front " . $_SERVER["SCRIPT_NAME"];',
        'assets/panel/app.js' => 'panel',
        'media/a/photo.png' => 'photo',
        'media/a/drawing.svg' => 'drawing',
        'media/a/script.php' => '<?php echo "ran";',
        'storage/database.sqlite' => 'private',
        'src/Application.php' => '<?php echo "ran";',
        'pro/panel/pro.js' => 'pro',
        'pro/src/Pro.php' => '<?php echo "ran";',
    ];

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname($root . '/' . $path))) {
            mkdir(dirname($root . '/' . $path), recursive: true);
        }

        file_put_contents($root . '/' . $path, $contents);
    }

    return $root;
}

it('serves Croon with the files the web server rules serve, and no others', function (): void {
    $root = servedFolder();
    $port = freePort();
    $served = [];

    [, $output] = serveCroon($root, [(string) $port], function () use ($port, &$served): void {
        foreach (['/assets/panel/app.js', '/media/a/photo.png', '/pro/panel/pro.js', '/install', '/media/a/missing.webp', '/media/a/drawing.svg', '/media/a/script.php', '/storage/database.sqlite', '/src/Application.php', '/pro/src/Pro.php', '/serve.php'] as $path) {
            $served[$path] = servedBody($port, $path);
        }
    });

    expect($served)->toBe([
        '/assets/panel/app.js' => 'panel',
        '/media/a/photo.png' => 'photo',
        '/pro/panel/pro.js' => 'pro',
        '/install' => 'front /index.php',
        '/media/a/missing.webp' => 'front /index.php',
        '/media/a/drawing.svg' => 'front /index.php',
        '/media/a/script.php' => 'front /index.php',
        '/storage/database.sqlite' => 'front /index.php',
        '/src/Application.php' => 'front /index.php',
        '/pro/src/Pro.php' => 'front /index.php',
        '/serve.php' => 'front /index.php',
    ])->and($output)->toContain(sprintf('http://127.0.0.1:%d/install', $port));
});

it('names the panel once Croon is installed', function (): void {
    $root = servedFolder();
    file_put_contents($root . '/config.php', '<?php return [];');
    $port = freePort();

    [, $output] = serveCroon($root, [(string) $port], function () use ($port): void {
        servedBody($port, '/admin');
    });

    expect($output)->toContain(sprintf('http://127.0.0.1:%d/admin', $port));
});

it('says which port to use when the one asked for is taken', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket ?: throw new RuntimeException(), false), ':'), 1);

    [$code, $output] = serveCroon(servedFolder(), [(string) $port]);

    expect($code)->toBe(1)->and($output)->toContain(sprintf('Port %d is in use.', $port));
});

it('refuses anything but one port', function (array $arguments): void {
    /** @var list<string> $arguments */
    expect(serveCroon(servedFolder(), $arguments))->toBe([2, "Usage: php serve.php [port]\n"]);
})->with([
    'a word' => [['start']],
    'a port out of range' => [['70000']],
    'two ports' => [['8000', '8001']],
]);
