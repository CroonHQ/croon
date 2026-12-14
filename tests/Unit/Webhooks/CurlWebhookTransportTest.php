<?php

declare(strict_types=1);

use Croon\Tests\Support\TemporaryInstallation;
use Croon\Webhooks\CurlWebhookTransport;

/**
 * Starts PHP's built-in server on a free port with a receiver that answers
 * every request with its method and path; answers the port and the process.
 *
 * @return array{0: int, 1: resource}
 */
function startReceiver(): array
{
    $root = TemporaryInstallation::create()->root;
    file_put_contents("{$root}/receiver.php", '<?php echo $_SERVER["REQUEST_METHOD"], " ", $_SERVER["REQUEST_URI"], " ", file_get_contents("php://input");');
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = $probe === false ? '' : (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);

    if ($probe !== false) {
        fclose($probe);
    }

    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$root}/receiver.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new LogicException('The receiver did not start.');
    }

    // Connection attempts warn until the server listens.
    set_error_handler(static fn(): bool => true);

    try {
        for ($tries = 0; $tries < 100 && fsockopen('127.0.0.1', $port) === false; $tries++) {
            usleep(50_000);
        }
    } finally {
        restore_error_handler();
    }

    return [$port, $process];
}

it('connects to the checked address, never through a proxy from the environment', function (): void {
    [$port, $process] = startReceiver();
    putenv('http_proxy=http://127.0.0.1:9');
    putenv('HTTP_PROXY=http://127.0.0.1:9');

    try {
        $result = (new CurlWebhookTransport())->post("http://localhost:{$port}/build", '127.0.0.1', ['X-Probe' => 'yes'], 'body', 3);
    } finally {
        putenv('http_proxy');
        putenv('HTTP_PROXY');
        proc_terminate($process);
    }

    expect($result->error)->toBeNull()
        ->and($result->statusCode)->toBe(200)
        ->and($result->excerpt)->toBe('POST /build body');
})->skip(! function_exists('curl_init'), 'The curl extension is not installed.');

it('connects only to the checked address, whatever the host name resolves to', function (): void {
    [$port, $process] = startReceiver();

    // `localhost` resolves to 127.0.0.1, where the receiver listens; the
    // address checked is IPv6 loopback, where nothing does.
    try {
        $result = (new CurlWebhookTransport())->post("http://localhost:{$port}/build", '::1', [], '', 3);
    } finally {
        proc_terminate($process);
    }

    expect($result->error)->toBe('connection_failed')
        ->and($result->statusCode)->toBeNull();
})->skip(! function_exists('curl_init'), 'The curl extension is not installed.');
