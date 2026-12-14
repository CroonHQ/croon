<?php

declare(strict_types=1);

use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\ReleaseFeed;
use Croon\Update\ReleaseKeys;
use Croon\Update\ReleaseSignature;

/**
 * Runs a script of `bin/` and returns its exit code and output.
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
function binScript(string $script, array $arguments): array
{
    $command = array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__, 3) . '/bin/' . $script, ...$arguments]);
    exec(implode(' ', $command) . ' 2>&1', $output, $code);

    return [$code, implode("\n", $output)];
}

/**
 * A built package folder, as bin/package leaves it before zipping, whose
 * autoloader is the repository's, and its archive.
 *
 * @return array{string, string}
 */
function builtPackage(): array
{
    $work = TemporaryInstallation::create()->storage('build');
    $package = $work . '/croon';
    $files = [
        'index.php' => "<?php // front controller\n",
        '.htaccess' => "RewriteEngine On\n",
        'src/Application.php' => "<?php // application\n",
        'vendor/autoload.php' => '<?php return require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n",
    ];
    $zip = new ZipArchive();
    mkdir($work . '/dist', 0777, true);
    $zip->open($work . '/dist/croon.zip', ZipArchive::CREATE);

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname($package . '/' . $path))) {
            mkdir(dirname($package . '/' . $path), 0777, true);
        }

        file_put_contents($package . '/' . $path, $contents);
        $zip->addFromString('croon/' . $path, $contents);
    }

    $zip->close();

    return [$package, $work . '/dist/croon.zip'];
}

it('makes a key pair whose secret stays in a private file', function (): void {
    $file = TemporaryInstallation::create()->storage('release.key');

    [$code, $public] = binScript('release-key', [$file]);
    $secret = base64_decode(trim((string) file_get_contents($file)), true);

    expect($code)->toBe(0)
        ->and(fileperms($file) & 0o777)->toBe(0o600)
        ->and(is_string($secret) && $secret !== '' ? base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) : '')->toBe($public)
        ->and(binScript('release-key', [$file])[0])->toBe(1);
});

it('signs a package so that installations verify its manifest and feed', function (): void {
    [$package, $archive] = builtPackage();
    $key = dirname($archive) . '/release.key';
    [, $public] = binScript('release-key', [$key]);

    [$code, $output] = binScript('sign-release', [$package, $archive, $key, 'https://example.com/notes']);
    $manifest = (new ReleaseSignature(ReleaseKeys::decode([$public])))->verify((string) file_get_contents(dirname($archive) . '/croon-' . Croon\Application::VERSION . '.json'));
    $feed = ReleaseFeed::parse((string) file_get_contents(dirname($archive) . '/stable.json'), 'https://updates.example.com/croon/stable.json')->latest;

    expect($code)->toBe(0)
        ->and($output)->toContain($public)
        ->and($manifest->version)->toBe(Croon\Application::VERSION)
        ->and($manifest->php)->toBe(Croon\Install\Requirements::MINIMUM_PHP)
        ->and($manifest->extensions)->toBe(['dom'])
        ->and($manifest->notes)->toBe('https://example.com/notes')
        ->and(array_keys($manifest->files))->toBe(['.htaccess', 'index.php', 'src/Application.php', 'vendor/autoload.php'])
        ->and($manifest->archiveSha256)->toBe(hash_file('sha256', $archive))
        ->and($feed->manifestUrl)->toBe('https://updates.example.com/croon/croon-' . Croon\Application::VERSION . '.json')
        ->and($feed->archiveUrl)->toBe('https://updates.example.com/croon/croon.zip')
        // What a page offering the download shows, as the manifest says it.
        ->and(json_decode((string) file_get_contents(dirname($archive) . '/stable.json'), true))->toMatchArray(['latest' => [
            'version' => $manifest->version,
            'manifest' => 'croon-' . $manifest->version . '.json',
            'archive' => 'croon.zip',
            'released' => $manifest->released,
            'bytes' => filesize($archive),
            'sha256' => hash_file('sha256', $archive),
        ]])
        // By major, as an object even when the only major is 0.
        ->and((string) file_get_contents(dirname($archive) . '/stable.json'))->toContain('"majors": {');
});

it('keeps the latest release of the other major versions of the feed published before', function (): void {
    [$package, $archive] = builtPackage();
    $key = dirname($archive) . '/release.key';
    binScript('release-key', [$key]);
    $major = Croon\Extension\Contract::version();
    $entry = static fn(string $version): array => ['version' => $version, 'manifest' => "croon-{$version}.json", 'archive' => "croon-{$version}.zip"];
    $newer = ($major + 1) . '.2.0';
    file_put_contents(dirname($archive) . '/published.json', json_encode([
        'product' => 'croon',
        'latest' => [...$entry($newer), 'released' => '2026-12-14', 'bytes' => 12, 'sha256' => 'abc'],
        'majors' => [(string) $major => $entry("{$major}.0.0"), (string) ($major + 1) => $entry($newer)],
    ], JSON_THROW_ON_ERROR));

    [$code] = binScript('sign-release', ['--feed', dirname($archive) . '/published.json', $package, $archive, $key]);
    $feed = ReleaseFeed::parse((string) file_get_contents(dirname($archive) . '/stable.json'), 'https://updates.example.com/croon/stable.json');

    $again = binScript('sign-release', ['--feed', dirname($archive) . '/stable.json', $package, $archive, $key]);
    file_put_contents(dirname($archive) . '/ahead.json', json_encode(['product' => 'croon', 'latest' => $entry("{$major}.999.0")], JSON_THROW_ON_ERROR));

    expect($code)->toBe(0)
        ->and($again[0])->toBe(0)
        ->and(binScript('sign-release', ['--feed', dirname($archive) . '/ahead.json', $package, $archive, $key])[0])->toBe(1)
        ->and($feed->latest->version)->toBe($newer)
        ->and($feed->majors[$major]->version)->toBe(Croon\Application::VERSION)
        ->and($feed->majors[$major + 1]->version)->toBe($newer)
        ->and(json_decode((string) file_get_contents(dirname($archive) . '/stable.json'), true))->toHaveKey('latest.sha256', 'abc');
});

it('refuses to sign without a secret key', function (): void {
    [$package, $archive] = builtPackage();
    file_put_contents(dirname($archive) . '/not-a-key', 'nope');

    expect(binScript('sign-release', [$package, $archive, dirname($archive) . '/not-a-key'])[0])->toBe(1)
        ->and(file_exists(dirname($archive) . '/stable.json'))->toBeFalse();
});

it('builds the single-file installer with the release settings', function (): void {
    [$package] = builtPackage();
    $output = dirname($package) . '/install.php';

    [$code] = binScript('build-web-installer', [dirname(__DIR__, 3) . '/web-installer/install.php', $package, $output]);
    $installer = (string) file_get_contents($output);
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($output), result_code: $lint);

    expect($code)->toBe(0)
        ->and($lint)->toBe(0)
        ->and($installer)->toContain("const FEED_URL = '" . ReleaseFeed::DEFAULT_URL . "';")
        ->and($installer)->toContain("const PUBLIC_KEYS = ['" . ReleaseKeys::PUBLIC_KEYS[0] . "'];")
        ->and($installer)->toContain("const MINIMUM_PHP = '" . Croon\Install\Requirements::MINIMUM_PHP . "';");
});
