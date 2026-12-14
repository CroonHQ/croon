<?php

declare(strict_types=1);

/**
 * Runs Croon on your own computer with PHP's built-in server, for trying it
 * or developing a site without Apache or nginx: `php serve.php [port]`.
 * Never for production, where the web server's own rules apply.
 *
 * The same file is the server's router. It serves files under `assets/` and
 * `media/`, the built panel code of Pro and extensions, and certificate
 * validation files directly and sends the rest to index.php, mirroring the
 * rules in .htaccess: scripts and pages in `media/` are never served (the
 * built-in server would run PHP files), and SVG goes through index.php,
 * which sends it with the policy the server rules give it.
 */
/** The built panel code of Pro and of extensions, as .htaccess serves it. */
const PANEL_CODE = '#^/(pro|extensions/[a-z0-9][a-z0-9-]*)/panel/.+\\.(js|css|woff2|png|jpe?g|webp)$#';

/** The certificate authority's validation files, as .htaccess serves them. */
const CERTIFICATE_VALIDATION = '#^/\\.well-known/((acme-challenge|cpanel-dcv)/[A-Za-z0-9_-]+|pki-validation/[A-Za-z0-9_-]+\\.txt)$#';

if (PHP_SAPI === 'cli') {
    // @phpstan-ignore smaller.alwaysFalse (this guard targets computers below the platform version)
    if (PHP_VERSION_ID < 80300) {
        fwrite(STDERR, 'Croon requires PHP 8.3 or later. This is PHP ' . PHP_VERSION . ".\n");
        exit(1);
    }

    $arguments = is_array($_SERVER['argv'] ?? null) ? array_slice($_SERVER['argv'], 1) : [];
    $port = filter_var($arguments[0] ?? 8000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

    if ($port === false || count($arguments) > 1) {
        fwrite(STDERR, "Usage: php serve.php [port]\n");
        exit(2);
    }

    // Asked first, because PHP's own message does not say what to do.
    $listening = @fsockopen('127.0.0.1', $port, $code, $message, 1);

    if ($listening !== false) {
        fclose($listening);
        fwrite(STDERR, sprintf("Port %d is in use. Choose another one, such as: php serve.php %d\n", $port, $port < 65535 ? $port + 1 : 8000));
        exit(1);
    }

    printf("Croon: http://127.0.0.1:%d/%s\nPress Ctrl+C to stop it.\n\n", $port, is_file(__DIR__ . '/config.php') ? 'admin' : 'install');

    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', __DIR__, __FILE__], [STDIN, STDOUT, STDERR], $pipes);

    exit($server === false ? 1 : proc_close($server));
}

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
$file = is_string($path) ? realpath(__DIR__ . $path) : false;

foreach (['assets', 'media'] as $folder) {
    $served = realpath(__DIR__ . '/' . $folder);

    $refused = $folder === 'media' && preg_match('/\.(php[0-9]?|phtml|phar|html?|svgz?|xml|htaccess)$/i', (string) $file) === 1;

    if ($served !== false && $file !== false && is_file($file) && ! $refused && str_starts_with($file, $served . DIRECTORY_SEPARATOR)) {
        return false;
    }
}

// The file itself, whatever the address climbs through, must be one of them.
$relative = $file !== false && str_starts_with($file, __DIR__ . DIRECTORY_SEPARATOR) ? str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen(__DIR__))) : null;

if ($relative !== null && is_file((string) $file) && (preg_match(PANEL_CODE, $relative) === 1 || preg_match(CERTIFICATE_VALIDATION, $relative) === 1)) {
    return false;
}

// For a file that exists, the built-in server names it as the script; index.php must see itself.
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';

require __DIR__ . '/index.php';
