<?php

/**
 * Croon single-file installer.
 *
 * Upload this one file by FTP to the folder where Croon should live and
 * open it in the browser. It checks the server, downloads the latest
 * release from the release feed, verifies its signature and every file,
 * unpacks it in this folder, deletes itself, and opens the installer
 * (`/install`). Hosts that block outbound connections need the release ZIP
 * instead (https://croon.dev/docs/installation).
 *
 * Uploaded beside a complete package made in another installation of
 * Croon, it installs the release the package carries instead, verified
 * the same way, so the server needs no outbound connection and starts on
 * the version the package was made with, and it moves the package into
 * `storage/packages/`, where it is never served and the installer finds it.
 *
 * It runs on PHP 7.4 and later, without extensions beyond those it checks
 * for, so it can tell the owner of an old server what to change before
 * Croon itself (PHP 8.3) can run. It does the work of the built-in
 * updater (src/Update/) with its own code, since that code is not on the
 * server yet; both read the same signed release format.
 *
 * Defining CROON_WEB_INSTALLER_TEST before including it loads its
 * functions without running the page, for the tests.
 */

declare(strict_types=1);

namespace CroonWebInstaller;

use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use ZipArchive;

/** The release feed; bin/package writes the release owner's. */
const FEED_URL = 'https://releases.croon.dev/stable.json';

/** Trusted release public keys, base64; bin/package writes those in src/Update/ReleaseKeys.php. */
const PUBLIC_KEYS = [];

/** The PHP version Croon needs; bin/package writes the release's. */
const MINIMUM_PHP = '8.3.0';

/** The folder every file of a release archive sits in. */
const ARCHIVE_ROOT = 'croon/';

/** Where a complete package keeps the signed manifest and archive of the release it carries. */
const PACKAGE_RELEASE_MANIFEST = 'release/manifest.json';
const PACKAGE_RELEASE_ARCHIVE = 'release/croon.zip';

/** The folder Croon keeps packages in, never served. */
const PACKAGES_FOLDER = 'storage/packages';

/**
 * A step that could not be done, with a message for the person installing.
 */
final class InstallerError extends RuntimeException {}

/**
 * The server checks, each with whether it passed and what to do if not.
 *
 * @param  list<string>  $extensions  loaded extensions, lowercase
 * @return list<array{id: string, passed: bool, help: string}>
 */
function requirements(string $phpVersion, array $extensions, bool $folderWritable, bool $outbound, string $minimumPhp = MINIMUM_PHP): array
{
    return [
        [
            'id' => 'php',
            'passed' => version_compare($phpVersion, $minimumPhp, '>='),
            'help' => 'Croon needs PHP ' . $minimumPhp . ' or later; this server runs PHP ' . $phpVersion . '. Choose a newer PHP version in your hosting control panel.',
        ],
        [
            'id' => 'extract',
            'passed' => in_array('zip', $extensions, true) || in_array('phar', $extensions, true),
            'help' => 'Unpacking the release needs the zip or phar PHP extension. Enable one in your hosting control panel.',
        ],
        [
            'id' => 'sodium',
            'passed' => in_array('sodium', $extensions, true),
            'help' => 'Verifying the release signature needs the sodium PHP extension. Enable it in your hosting control panel.',
        ],
        [
            'id' => 'writable',
            'passed' => $folderWritable,
            'help' => 'The web server cannot write in this folder. Give it write permission with your FTP client.',
        ],
        [
            'id' => 'outbound',
            'passed' => $outbound,
            'help' => 'This server cannot download files (it has neither curl nor allow_url_fopen). Download the Croon ZIP, unzip it, and upload its contents by FTP instead.',
        ],
    ];
}

/**
 * Whether every check passed.
 *
 * @param  list<array{id: string, passed: bool, help: string}>  $requirements
 */
function all_passed(array $requirements): bool
{
    foreach ($requirements as $requirement) {
        if (! $requirement['passed']) {
            return false;
        }
    }

    return true;
}

/**
 * `$reference` as an absolute URL: as it is when it has a scheme, otherwise
 * next to `$base` (or from its host's root, with a leading `/`).
 */
function resolve_url(string $base, string $reference): string
{
    if (preg_match('#^https?://\S+$#iD', $reference) === 1) {
        return $reference;
    }

    if ($reference === '' || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:|^//|\s#', $reference) === 1 || preg_match('#^(https?://[^/?\#]+)([^?\#]*)#i', $base, $parts) !== 1) {
        throw new InstallerError('The release feed links to an address that cannot be fetched.');
    }

    if (substr($reference, 0, 1) === '/') {
        return $parts[1] . $reference;
    }

    $slash = strrpos($parts[2], '/');

    return $parts[1] . ($slash === false ? '' : substr($parts[2], 0, $slash)) . '/' . $reference;
}

/**
 * The latest release a feed names: its version and the absolute URLs of its
 * signed manifest and archive.
 *
 * @return array{version: string, manifest: string, archive: string}
 */
function parse_feed(string $json, string $feedUrl): array
{
    $data = json_decode($json, true);
    $latest = is_array($data) && ($data['product'] ?? null) === 'croon' ? ($data['latest'] ?? null) : null;

    if (! is_array($latest) || ! is_string($latest['version'] ?? null) || ! is_string($latest['manifest'] ?? null) || ! is_string($latest['archive'] ?? null)) {
        throw new InstallerError('The release feed does not name a release.');
    }

    return [
        'version' => $latest['version'],
        'manifest' => resolve_url($feedUrl, $latest['manifest']),
        'archive' => resolve_url($feedUrl, $latest['archive']),
    ];
}

/**
 * The trusted keys among `$keys` (base64), as raw bytes.
 *
 * @param  list<string>  $keys
 * @return list<non-empty-string>
 */
function decode_keys(array $keys): array
{
    $decoded = [];

    foreach ($keys as $key) {
        $raw = base64_decode($key, true);

        if (is_string($raw) && strlen($raw) === 32) {
            $decoded[] = $raw;
        }
    }

    return $decoded;
}

/**
 * Whether `$path` is a plain relative path that stays inside the folder.
 */
function is_safe_path(string $path): bool
{
    return strlen($path) <= 400 && preg_match('#^(?!.*(?:^|/)\.\.?(?:/|$))[A-Za-z0-9._@+-]+(?:/[A-Za-z0-9._@+-]+)*$#D', $path) === 1;
}

/**
 * The release a signed manifest describes, once its Ed25519 signature
 * verifies with one of `$keys` (raw bytes): `version`, `php`, `archive`
 * (`file`, `bytes`, `sha256`), and `files` (path => [sha256, bytes]).
 *
 * @param  list<non-empty-string>  $keys
 * @return array{version: string, php: string, archive: array{file: string, bytes: int, sha256: string}, files: array<string, array{string, int}>}
 */
function verify_manifest(string $envelope, array $keys): array
{
    if (! function_exists('sodium_crypto_sign_verify_detached')) {
        throw new InstallerError('Verifying the release needs the sodium PHP extension.');
    }

    if ($keys === []) {
        throw new InstallerError('This installer trusts no release key. Download the Croon ZIP and upload it by FTP instead.');
    }

    $data = json_decode($envelope, true);
    $payload = is_array($data) ? ($data['payload'] ?? null) : null;
    $signature = is_array($data) && is_string($data['signature'] ?? null) ? base64_decode($data['signature'], true) : false;

    if (! is_array($data) || ($data['format'] ?? null) !== 1 || ! is_string($payload) || ! is_string($signature) || strlen($signature) !== 64) {
        throw new InstallerError('The release manifest is damaged.');
    }

    $verified = false;

    foreach ($keys as $key) {
        if (sodium_crypto_sign_verify_detached($signature, $payload, $key)) {
            $verified = true;
        }
    }

    if (! $verified) {
        throw new InstallerError('The release is not signed by Croon. Nothing was installed.');
    }

    return read_manifest($payload);
}

/**
 * @return array{version: string, php: string, archive: array{file: string, bytes: int, sha256: string}, files: array<string, array{string, int}>}
 */
function read_manifest(string $payload): array
{
    $manifest = json_decode($payload, true);
    $archive = is_array($manifest) ? ($manifest['archive'] ?? null) : null;
    $files = is_array($manifest) ? ($manifest['files'] ?? null) : null;

    if (
        ! is_array($manifest) || ($manifest['product'] ?? null) !== 'croon'
        || ! is_string($manifest['version'] ?? null) || ! is_string($manifest['php'] ?? null)
        || ! is_array($archive) || ! is_string($archive['file'] ?? null) || ! is_int($archive['bytes'] ?? null) || ! is_string($archive['sha256'] ?? null)
        || ! is_array($files) || $files === []
    ) {
        throw new InstallerError('The release manifest is damaged.');
    }

    $checked = [];

    foreach ($files as $path => $file) {
        if (! is_string($path) || ! is_safe_path($path) || ! is_array($file) || ! is_string($file[0] ?? null) || ! is_int($file[1] ?? null)) {
            throw new InstallerError('The release manifest lists an unsafe file.');
        }

        $checked[$path] = [$file[0], $file[1]];
    }

    return [
        'version' => $manifest['version'],
        'php' => $manifest['php'],
        'archive' => ['file' => $archive['file'], 'bytes' => $archive['bytes'], 'sha256' => $archive['sha256']],
        'files' => $checked,
    ];
}

/**
 * Files of the release that already exist in `$folder`: installing over
 * them could overwrite someone's work, so the installer stops.
 *
 * @param  array<string, array{string, int}>  $files
 * @return list<string>
 */
function conflicts(string $folder, array $files): array
{
    $found = [];

    foreach (array_keys($files) as $path) {
        $top = explode('/', $path)[0];

        if (file_exists($folder . '/' . $top) && ! in_array($top, $found, true)) {
            $found[] = $top;
        }
    }

    return $found;
}

/**
 * Checks that the files under `$folder` are exactly those of `$files`,
 * with their SHA-256 and size.
 *
 * @param  array<string, array{string, int}>  $files
 */
function verify_files(string $folder, array $files): void
{
    $seen = 0;
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));

    foreach ($entries as $entry) {
        if (! $entry instanceof SplFileInfo || $entry->isDir()) {
            continue;
        }

        $path = substr($entry->getPathname(), strlen($folder) + 1);
        $expected = $files[str_replace('\\', '/', $path)] ?? null;

        if ($entry->isLink() || $expected === null || $entry->getSize() !== $expected[1] || ! hash_equals($expected[0], (string) hash_file('sha256', $entry->getPathname()))) {
            throw new InstallerError('A file of the release does not match its signature: ' . $path . '. Nothing was installed.');
        }

        $seen++;
    }

    if ($seen !== count($files)) {
        throw new InstallerError('The release archive is incomplete. Nothing was installed.');
    }
}

/** The largest feed or manifest read; an archive is capped at its signed size. */
const MAX_DOCUMENT_BYTES = 4194304;

/**
 * Fetches a URL with curl or PHP's stream wrapper, passing the body to
 * `$write` piece by piece and stopping past `$maxBytes`; returns the status.
 *
 * @param  callable(string): void  $write
 */
function fetch(string $url, int $maxBytes, callable $write, int $timeout = 120): int
{
    if (preg_match('#^https?://#i', $url) !== 1) {
        throw new InstallerError('Only http and https addresses can be fetched.');
    }

    $received = 0;
    $capped = function (string $piece) use (&$received, $maxBytes, $write, $url): void {
        $received += strlen($piece);

        if ($received > $maxBytes) {
            throw new InstallerError('The answer of ' . $url . ' is larger than expected. Nothing was installed.');
        }

        $write($piece);
    };

    if (function_exists('curl_init')) {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new InstallerError('This server cannot download files.');
        }

        $failure = null;
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Croon web installer',
            // Returning fewer bytes than given stops the transfer.
            CURLOPT_WRITEFUNCTION => function ($handle, string $piece) use ($capped, &$failure): int {
                try {
                    $capped($piece);
                } catch (InstallerError $exception) {
                    $failure = $exception;

                    return 0;
                }

                return strlen($piece);
            },
        ]);
        $done = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($failure instanceof InstallerError) {
            throw $failure;
        }

        if ($done === false) {
            throw new InstallerError('Could not reach ' . $url . ': ' . curl_error($handle));
        }

        return $status;
    }

    $context = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'user_agent' => 'Croon web installer']]);
    $source = @fopen($url, 'rb', false, $context);

    if ($source === false) {
        throw new InstallerError('Could not reach ' . $url . '.');
    }

    try {
        $status = 0;
        $lines = stream_get_meta_data($source)['wrapper_data'] ?? [];

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        while (! feof($source)) {
            $piece = fread($source, 65536);

            if ($piece === false) {
                throw new InstallerError('The download of ' . $url . ' broke off.');
            }

            $capped($piece);
        }
    } finally {
        fclose($source);
    }

    return $status;
}

/**
 * The body of a small document (a feed or a manifest) that answers 200.
 */
function download(string $url): string
{
    $body = '';
    $status = fetch($url, MAX_DOCUMENT_BYTES, function (string $piece) use (&$body): void {
        $body .= $piece;
    });

    if ($status !== 200) {
        throw new InstallerError('Downloading ' . $url . ' failed with HTTP ' . $status . '.');
    }

    return $body;
}

/**
 * Writes the body of `$url` to `$path`, at most `$maxBytes`, without
 * holding it in memory.
 */
function download_to(string $url, string $path, int $maxBytes): void
{
    $file = @fopen($path, 'wb');

    if ($file === false) {
        throw new InstallerError('The web server cannot write in this folder.');
    }

    try {
        $status = fetch($url, $maxBytes, function (string $piece) use ($file): void {
            if (fwrite($file, $piece) !== strlen($piece)) {
                throw new InstallerError('The web server could not write the download. The disk may be full.');
            }
        });
    } finally {
        fclose($file);
    }

    if ($status !== 200) {
        throw new InstallerError('Downloading ' . $url . ' failed with HTTP ' . $status . '.');
    }
}

/**
 * Moves `$entries` of `$from` into `$folder`. If one cannot move, those
 * already moved go back, so the folder is left as it was.
 *
 * @param  list<string>  $entries
 */
function move_into_place(string $from, string $folder, array $entries): void
{
    $moved = [];

    foreach ($entries as $entry) {
        if (file_exists($folder . '/' . $entry) || ! @rename($from . '/' . $entry, $folder . '/' . $entry)) {
            $left = [];

            foreach (array_reverse($moved) as $back) {
                if (! @rename($folder . '/' . $back, $from . '/' . $back)) {
                    $left[] = $back;
                }
            }

            throw new InstallerError('Could not move ' . $entry . ' into place. ' . ($left === [] ? 'Nothing was installed.' : 'Delete these by FTP, then try again: ' . implode(', ', $left) . '.'));
        }

        $moved[] = $entry;
    }
}

/**
 * Unpacks `$archive` into `$target` with ZipArchive, or PharData where the
 * zip extension is missing.
 */
function unpack_archive(string $archive, string $target): void
{
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();

        if ($zip->open($archive) !== true || ! $zip->extractTo($target)) {
            throw new InstallerError('The release archive could not be unpacked.');
        }

        $zip->close();

        return;
    }

    try {
        (new PharData($archive))->extractTo($target, null, true);
    } catch (Throwable $exception) {
        throw new InstallerError('The release archive could not be unpacked: ' . $exception->getMessage());
    }
}

/**
 * Deletes a folder and everything in it, without following links.
 */
function remove_tree(string $folder): void
{
    if (! is_dir($folder)) {
        return;
    }

    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($entries as $entry) {
        if ($entry instanceof SplFileInfo) {
            $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
    }

    @rmdir($folder);
}

/**
 * The contents of entry `$name` of ZIP `$archive`, at most `$maxBytes`, or
 * null when it has none, with ZipArchive or PharData.
 */
function zip_entry(string $archive, string $name, int $maxBytes): ?string
{
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();

        if ($zip->open($archive) !== true) {
            return null;
        }

        $stat = $zip->statName($name);
        $contents = is_array($stat) && $stat['size'] <= $maxBytes ? $zip->getFromName($name) : false;
        $zip->close();

        return is_string($contents) ? $contents : null;
    }

    $path = 'phar://' . $archive . '/' . $name;

    try {
        return is_file($path) && filesize($path) <= $maxBytes ? (string) file_get_contents($path) : null;
    } catch (Throwable $exception) {
        return null;
    }
}

/**
 * Copies entry `$name` of ZIP `$archive` to `$target` through streams.
 */
function copy_zip_entry(string $archive, string $name, string $target): void
{
    $zip = null;

    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();

        if ($zip->open($archive) !== true) {
            throw new InstallerError('The release in the package could not be read.');
        }

        $source = $zip->getStream($name);
    } else {
        $source = @fopen('phar://' . $archive . '/' . $name, 'rb');
    }

    $out = @fopen($target, 'wb');

    try {
        if ($source === false || $out === false || stream_copy_to_stream($source, $out) === false) {
            throw new InstallerError('The release in the package could not be read.');
        }
    } finally {
        if (is_resource($source)) {
            fclose($source);
        }

        if (is_resource($out)) {
            fclose($out);
        }

        if ($zip !== null) {
            $zip->close();
        }
    }
}

/**
 * The complete Croon package uploaded beside this installer, the latest
 * made when there are several: its path, and the signed manifest of the
 * release it carries, or null when it carries none. Null when there is
 * no such package.
 *
 * @return array{path: string, release: string|null}|null
 */
function find_package(string $folder): ?array
{
    $found = null;

    foreach (glob($folder . '/*') ?: [] as $path) {
        if (! is_file($path) || strtolower(substr($path, -4)) !== '.zip' || basename($path)[0] === '.') {
            continue;
        }

        $manifest = json_decode((string) zip_entry($path, 'manifest.json', MAX_DOCUMENT_BYTES), true);

        if (! is_array($manifest) || ($manifest['generator'] ?? null) !== 'Croon' || ($manifest['type'] ?? null) !== 'complete') {
            continue;
        }

        $createdAt = is_string($manifest['createdAt'] ?? null) ? $manifest['createdAt'] : '';

        if ($found === null || strcmp($createdAt, $found['createdAt']) > 0) {
            $release = is_array($manifest['release'] ?? null) ? zip_entry($path, PACKAGE_RELEASE_MANIFEST, MAX_DOCUMENT_BYTES) : null;
            $found = ['path' => $path, 'release' => $release, 'createdAt' => $createdAt];
        }
    }

    return $found === null ? null : ['path' => $found['path'], 'release' => $found['release']];
}

/**
 * Moves the Croon packages beside this installer into the packages
 * folder, where they are never served and the installer finds them. One
 * that cannot move stays: the installer moves it on its first visit.
 */
function keep_packages(string $folder): void
{
    $target = $folder . '/' . PACKAGES_FOLDER;

    foreach (glob($folder . '/*') ?: [] as $path) {
        if (! is_file($path) || strtolower(substr($path, -4)) !== '.zip' || basename($path)[0] === '.') {
            continue;
        }

        $manifest = json_decode((string) zip_entry($path, 'manifest.json', MAX_DOCUMENT_BYTES), true);

        // One whose name the folder holds already stays: the installer moves it under another name.
        if (is_array($manifest) && ($manifest['generator'] ?? null) === 'Croon' && ! file_exists($target . '/' . basename($path)) && (is_dir($target) || @mkdir($target, 0755, true))) {
            @rename($path, $target . '/' . basename($path));
        }
    }
}

/**
 * Downloads, verifies, and unpacks the latest release into `$folder`, and
 * returns its version; with `$package`, the release it carries instead,
 * when it carries one, and the package is then moved where the installer
 * finds it. Nothing lands in `$folder` until every file was checked
 * against the signed manifest.
 *
 * @param  array{path: string, release: string|null}|null  $package
 * @param  list<non-empty-string>  $keys  raw public keys
 */
function install(string $folder, string $feedUrl, array $keys, ?array $package = null): string
{
    $carried = $package === null ? null : $package['release'];
    $packagePath = $package === null ? '' : $package['path'];

    if ($carried === null) {
        $release = parse_feed(download($feedUrl), $feedUrl);
        $manifest = verify_manifest(download($release['manifest']), $keys);

        if ($manifest['version'] !== $release['version']) {
            throw new InstallerError('The release feed and the signed manifest name different versions.');
        }
    } else {
        $manifest = verify_manifest($carried, $keys);
    }

    if (version_compare(PHP_VERSION, $manifest['php'], '<')) {
        throw new InstallerError('Croon ' . $manifest['version'] . ' needs PHP ' . $manifest['php'] . ' or later; this server runs PHP ' . PHP_VERSION . '.');
    }

    $existing = conflicts($folder, $manifest['files']);

    if ($existing !== []) {
        throw new InstallerError('This folder already holds ' . implode(', ', $existing) . '. Install Croon in an empty folder, or remove them by FTP first.');
    }

    $work = $folder . '/.croon-install-' . bin2hex(random_bytes(6));
    $archive = $work . '.zip';

    try {
        if ($carried === null) {
            download_to($release['archive'], $archive, $manifest['archive']['bytes']);
        } else {
            copy_zip_entry($packagePath, PACKAGE_RELEASE_ARCHIVE, $archive);
        }

        clearstatcache(true, $archive);

        if (filesize($archive) !== $manifest['archive']['bytes'] || ! hash_equals($manifest['archive']['sha256'], (string) hash_file('sha256', $archive))) {
            throw new InstallerError(($carried === null ? 'The downloaded release' : 'The release in the package') . ' does not match its signature. Nothing was installed.');
        }

        if (! @mkdir($work)) {
            throw new InstallerError('The web server cannot write in this folder.');
        }

        unpack_archive($archive, $work);
        $unpacked = $work . '/' . rtrim(ARCHIVE_ROOT, '/');

        if (! is_dir($unpacked)) {
            throw new InstallerError('The release archive is damaged.');
        }

        verify_files($unpacked, $manifest['files']);
        move_into_place($unpacked, $folder, array_values(array_diff(scandir($unpacked) ?: [], ['.', '..'])));
    } finally {
        if (is_file($archive)) {
            unlink($archive);
        }

        remove_tree($work);
    }

    if ($package !== null) {
        keep_packages($folder);
    }

    return $manifest['version'];
}

/**
 * Shows that the install started, since it runs in one request that can take
 * a minute: the button turns busy, the status line appears, and Check again
 * stops answering. A page the browser restores from its history loads again,
 * so its button is not left busy.
 */
const BUSY_SCRIPT = 'document.querySelector(".step").addEventListener("submit",function(event){'
    . 'var form=event.currentTarget,button=form.querySelector("[type=submit]");'
    . 'button.disabled=true;button.textContent="Installing\u2026";form.setAttribute("aria-busy","true");'
    . 'form.querySelector(".step__status").hidden=false;'
    . 'var again=form.querySelector(".button--secondary");'
    . 'again.setAttribute("aria-disabled","true");again.addEventListener("click",function(click){click.preventDefault()})});'
    . 'window.addEventListener("pageshow",function(event){if(event.persisted)location.reload()});';

/**
 * The page's look: the panel installer's card, colours, and status pills,
 * written out here because the panel's styles are not on the server yet.
 */
const STYLES = ':root{--text:#17181c;--muted:#62666e;--border:#e8e9ec;--border-strong:#d8dade;--surface:#f4f4f6;--background:#fff;--raised:#fff;--hover:rgb(0 0 0/4%);'
    . '--accent:#5b5bd6;--accent-hover:#4f4fc6;--on-accent:#fff;--success:#047857;--success-soft:#d1fae5;--danger:#c93838;--danger-soft:rgb(201 56 56/10%);--shadow:0 1px 2px rgb(0 0 0/4%);color-scheme:light}'
    . '@media (prefers-color-scheme:dark){:root{--text:#ececee;--muted:#a0a3aa;--border:#232327;--border-strong:#2f3035;--surface:#0e0e10;--background:#141416;--raised:#1a1a1d;--hover:rgb(255 255 255/4%);'
    . '--accent:#7c7cf0;--accent-hover:#8d8df5;--on-accent:#0d0d14;--success:#34d399;--success-soft:rgb(16 185 129/16%);--danger:#ef6b6b;--danger-soft:rgb(239 107 107/12%);--shadow:none;color-scheme:dark}}'
    . '*,*::before,*::after{box-sizing:border-box}body{margin:0;font:.875rem/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--text);background:var(--surface);-webkit-font-smoothing:antialiased}'
    . '.installer{min-height:100vh;min-height:100dvh;padding:2.5rem 1rem}h1,h2{font-weight:600;letter-spacing:-.01em}.installer__card{display:grid;gap:1.5rem;max-width:36rem;margin:0 auto;padding:2rem;background:var(--background);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow)}'
    . '.installer__brand{display:flex;gap:.75rem;align-items:center}.installer__logo{display:grid;flex:none;place-items:center;width:2rem;height:2rem;font-weight:600;color:var(--on-accent);background:var(--accent);border-radius:8px}.installer__title{margin:0;font-size:1.125rem}'
    . '.step{display:grid;gap:1.5rem}.step__title{margin:0;font-size:1rem}.step__intro{margin:-1rem 0 0;font-size:.8125rem;color:var(--muted)}.step__alert{margin:0;color:var(--danger)}.step__status{margin:0;font-size:.8125rem;color:var(--muted)}.step__actions{display:flex;flex-wrap:wrap;gap:.75rem;justify-content:flex-end}'
    . '.requirements{display:grid;margin:0;padding:0;list-style:none;border:1px solid var(--border);border-radius:10px}.requirements__item{display:grid;grid-template-columns:1fr auto;gap:.25rem 1rem;align-items:center;padding:.75rem 1rem;font-size:.8125rem}.requirements__item+.requirements__item{border-top:1px solid var(--border)}'
    . '.requirements__state{display:inline-flex;gap:.375rem;align-items:center;padding:.0625rem .5rem .0625rem .375rem;font-size:.75rem;font-weight:500;border-radius:999px}.requirements__state::before{width:.375rem;height:.375rem;background:currentcolor;border-radius:50%;content:""}'
    . '.requirements__item--passed .requirements__state{color:var(--success);background:var(--success-soft)}.requirements__item--failed .requirements__state{color:var(--danger);background:var(--danger-soft)}.requirements__help{grid-column:1/-1;color:var(--muted)}'
    . '.button{display:inline-flex;align-items:center;height:2rem;padding:0 .75rem;font:inherit;font-size:.8125rem;font-weight:500;line-height:1;text-decoration:none;white-space:nowrap;border:1px solid transparent;border-radius:7px;cursor:pointer}.button:disabled,.button[aria-disabled=true]{cursor:not-allowed;opacity:.55}'
    . '.button--primary{color:var(--on-accent);background:var(--accent)}.button--primary:hover:not(:disabled){background:var(--accent-hover)}.button--secondary{color:var(--text);background:var(--raised);border-color:var(--border-strong)}.button--secondary:hover{background:var(--hover)}'
    . '.button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}@media (max-width:39.99rem){.installer__card{padding:1.5rem 1rem}}';

/**
 * Escapes text for HTML.
 */
function e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Sends the page: the checks and the install button, or what went wrong.
 *
 * @param  list<array{id: string, passed: bool, help: string}>  $requirements
 * @param  array{path: string, release: string|null}|null  $package
 */
function render(array $requirements, string $error = '', ?array $package = null): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo page($requirements, $error, $package);
}

/**
 * The page's HTML, with the look of the panel installer it leads to; with
 * `$package`, it says the package will be installed from.
 *
 * @param  list<array{id: string, passed: bool, help: string}>  $requirements
 * @param  array{path: string, release: string|null}|null  $package
 */
function page(array $requirements, string $error = '', ?array $package = null): string
{
    $passed = all_passed($requirements);
    $labels = [
        'php' => 'PHP ' . MINIMUM_PHP . ' or later',
        'extract' => 'Unpacking archives (zip or phar)',
        'sodium' => 'Verifying signatures (sodium)',
        'writable' => 'Writable folder',
        'outbound' => 'Downloading files',
    ];
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">';
    $html .= '<title>Install Croon</title><style>' . STYLES . '</style></head><body><main class="installer"><div class="installer__card">';
    $html .= '<div class="installer__brand"><span class="installer__logo" aria-hidden="true">C</span><h1 class="installer__title">Install Croon</h1></div>';
    $html .= '<form class="step" method="post"><h2 class="step__title">Server</h2>';
    if ($package === null) {
        $intro = 'This installer checks the server, downloads the latest Croon release, verifies its signature, and unpacks it in this folder.';
    } elseif ($package['release'] === null) {
        // Never the package's name: until it is moved, its name is what keeps it from being downloaded.
        $intro = 'This installer checks the server, downloads the latest Croon release, verifies its signature, and unpacks it in this folder. Then the installer restores the package uploaded beside it.';
    } else {
        $intro = 'This installer checks the server, verifies the signature of the Croon release that the package beside it carries, and unpacks it in this folder. Then the installer restores the package.';
    }

    $html .= '<p class="step__intro">' . e($intro) . '</p>';

    if ($error !== '') {
        $html .= '<p class="step__alert" role="alert">' . e($error) . '</p>';
    }

    $html .= '<ul class="requirements">';

    foreach ($requirements as $requirement) {
        $state = $requirement['passed'] ? 'passed' : 'failed';
        $html .= '<li class="requirements__item requirements__item--' . $state . '">';
        $html .= '<span class="requirements__label">' . e($labels[$requirement['id']] ?? $requirement['id']) . '</span>';
        $html .= '<span class="requirements__state">' . ($requirement['passed'] ? 'OK' : 'Missing') . '</span>';
        $html .= $requirement['passed'] ? '' : '<span class="requirements__help">' . e($requirement['help']) . '</span>';
        $html .= '</li>';
    }

    $carried = $package !== null && $package['release'] !== null;
    // Installing takes a while in one request: once it starts, the button turns busy so it is not pressed again.
    $busy = $carried
        ? 'Croon is being verified and unpacked. This can take a minute: keep this page open.'
        : 'Croon is being downloaded, verified, and unpacked. This can take a minute: keep this page open.';

    $html .= '</ul><p class="step__status" role="status" hidden>' . e($busy) . '</p>';
    $html .= '<div class="step__actions"><a class="button button--secondary" href="">Check again</a>';
    $html .= '<button class="button button--primary" type="submit"' . ($passed ? '' : ' disabled') . '>' . ($carried ? 'Install' : 'Download and install') . '</button></div>';
    $html .= '</form></div></main><script>' . BUSY_SCRIPT . '</script></body></html>';

    return $html;
}

/**
 * Runs the page: checks on GET; on POST, installs and opens /install.
 */
function main(): void
{
    $folder = __DIR__;
    $extensions = array_map('strtolower', get_loaded_extensions());
    $package = find_package($folder);
    // A package that carries the release needs no download.
    $outbound = ($package !== null && $package['release'] !== null) || function_exists('curl_init') || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
    $requirements = requirements(PHP_VERSION, $extensions, is_writable($folder), $outbound);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || ! all_passed($requirements)) {
        render($requirements, '', $package);

        return;
    }

    // A host that disables it keeps its own limit.
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    try {
        install($folder, FEED_URL, decode_keys(PUBLIC_KEYS), $package);
    } catch (Throwable $exception) {
        http_response_code(500);
        render($requirements, $exception instanceof InstallerError ? $exception->getMessage() : 'The installation failed: ' . $exception->getMessage(), $package);

        return;
    }

    @unlink(__FILE__);
    $base = rtrim(str_replace('\\', '/', dirname(is_string($_SERVER['SCRIPT_NAME'] ?? null) ? $_SERVER['SCRIPT_NAME'] : '/')), '/');
    header('Location: ' . $base . '/install/', true, 303);
}

if (! defined('CROON_WEB_INSTALLER_TEST')) {
    main();
}
