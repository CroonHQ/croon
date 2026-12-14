<?php

/**
 * A license service for development and the end-to-end tests, never
 * shipped: `composer license-service` serves it on 127.0.0.1:8300 for an
 * installation whose config.php names it (`updates.licenses`).
 *
 * - `POST /v1/activations` and `POST /v1/renewals` accept any key except
 *   those that start with `REFUSED`, and answer no token, as the local
 *   hosts a developer works on need none.
 * - `POST /v1/pro` offers the newest Croon Pro release for the contract
 *   asked, among the signed release manifests (`croon-pro-<version>.json`)
 *   in the releases folder: `CROON_RELEASES`, or `../pro/dist` beside this
 *   checkout, where Pro's `bin/package` writes them.
 * - `GET /files/<name>` serves a file of that folder, ranges included.
 *
 * The installation must trust the key those releases are signed with
 * (`updates.keys`), as for any development copy of Pro.
 */

declare(strict_types=1);

$folder = getenv('CROON_RELEASES') ?: dirname(__DIR__, 2) . '/pro/dist';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = (string) parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$range = $_SERVER['HTTP_RANGE'] ?? '';

/**
 * @param  array<string, mixed>  $body
 */
function answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode((object) $body, JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * The newest release in `$folder` made for `$contract`, as `/v1/pro` names it.
 *
 * @return array{version: string, manifest: string, archive: string}|null
 */
function newest(string $folder, int $contract): ?array
{
    $found = null;

    foreach (glob($folder . '/croon-pro-*.json') ?: [] as $file) {
        $envelope = json_decode((string) file_get_contents($file), true);
        $payload = is_array($envelope) && is_string($envelope['payload'] ?? null) ? json_decode($envelope['payload'], true) : null;

        if (! is_array($payload) || ($payload['product'] ?? null) !== 'croon-pro' || ($payload['contract'] ?? null) !== $contract || ! is_string($payload['version'] ?? null) || ! is_array($payload['archive'] ?? null) || ! is_string($payload['archive']['file'] ?? null)) {
            continue;
        }

        if ($found === null || version_compare($payload['version'], $found['version'], '>')) {
            $found = ['version' => $payload['version'], 'manifest' => 'files/' . basename($file), 'archive' => 'files/' . $payload['archive']['file']];
        }
    }

    return $found;
}

if ($method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    $key = is_string($body['key'] ?? null) ? $body['key'] : '';

    if ($key === '' || str_starts_with($key, 'REFUSED')) {
        answer(403, ['error' => 'invalid_key']);
    }

    match ($path) {
        '/v1/activations', '/v1/renewals' => answer(200, ['token' => null, 'domains' => []]),
        '/v1/pro' => answer(200, ['release' => newest($folder, is_int($body['contract'] ?? null) ? $body['contract'] : -1)]),
        default => answer(404, []),
    };
}

$file = $folder . '/' . basename(substr($path, strlen('/files/')));

if (! str_starts_with($path, '/files/') || ! is_file($file)) {
    http_response_code(404);
    exit;
}

$size = (int) filesize($file);
$from = 0;
$to = $size - 1;

if (is_string($range) && preg_match('/^bytes=(\d+)-(\d*)$/', $range, $match) === 1) {
    $from = (int) $match[1];
    $to = $match[2] === '' ? $size - 1 : min((int) $match[2], $size - 1);
    http_response_code(206);
    header(sprintf('Content-Range: bytes %d-%d/%d', $from, $to, $size));
}

header('Content-Type: application/octet-stream');
header('Content-Length: ' . ($to - $from + 1));
echo (string) file_get_contents($file, offset: $from, length: max(1, $to - $from + 1));
