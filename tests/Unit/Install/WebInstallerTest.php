<?php

declare(strict_types=1);

use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\TemporaryInstallation;
use CroonWebInstaller\InstallerError;

use function CroonWebInstaller\all_passed;
use function CroonWebInstaller\conflicts;
use function CroonWebInstaller\decode_keys;
use function CroonWebInstaller\find_package;
use function CroonWebInstaller\install;
use function CroonWebInstaller\is_safe_path;
use function CroonWebInstaller\move_into_place;
use function CroonWebInstaller\page;
use function CroonWebInstaller\parse_feed;
use function CroonWebInstaller\requirements;
use function CroonWebInstaller\unpack_archive;
use function CroonWebInstaller\verify_files;
use function CroonWebInstaller\verify_manifest;

if (! defined('CROON_WEB_INSTALLER_TEST')) {
    define('CROON_WEB_INSTALLER_TEST', true);
}

require_once dirname(__DIR__, 3) . '/web-installer/install.php';

/**
 * The message `$step` fails with.
 */
function installerError(Closure $step): string
{
    try {
        $step();
    } catch (InstallerError $exception) {
        return $exception->getMessage();
    }

    return '';
}

function curlHandle(string $url): CurlHandle
{
    $handle = curl_init($url);
    curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);

    return $handle;
}

function webRelease(string $version = '1.0.0'): FakeRelease
{
    return FakeRelease::build(TemporaryInstallation::create()->storage('release'), $version, [
        'index.php' => "<?php // front controller\n",
        'src/Application.php' => "<?php // application\n",
        '.htaccess' => "RewriteEngine On\n",
    ]);
}

it('tells an old server what it lacks', function (): void {
    $checks = requirements('7.4.33', ['curl', 'json'], false, true, '8.3.0');
    $failed = array_values(array_filter($checks, static fn(array $check): bool => ! $check['passed']));

    expect(array_column($failed, 'id'))->toBe(['php', 'extract', 'sodium', 'writable'])
        ->and($failed[0]['help'])->toContain('PHP 8.3.0')->toContain('7.4.33')
        ->and(all_passed($checks))->toBeFalse()
        ->and(all_passed(requirements('8.3.1', ['phar', 'sodium'], true, true, '8.3.0')))->toBeTrue()
        ->and(all_passed(requirements('8.3.1', ['zip', 'sodium'], true, false, '8.3.0')))->toBeFalse();
});

it('shows each check as a status and offers to install only when all pass', function (): void {
    $blocked = page(requirements('8.2.0', ['zip', 'sodium'], true, true, '8.3.0'), 'The release <signature> does not match.');
    $ready = page(requirements('8.3.1', ['zip', 'sodium'], true, true, '8.3.0'));

    expect($blocked)->toContain('<li class="requirements__item requirements__item--failed">')
        ->toContain('<span class="requirements__state">Missing</span>')
        ->toContain('this server runs PHP 8.2.0')
        ->toContain('<p class="step__alert" role="alert">The release &lt;signature&gt; does not match.</p>')
        ->toContain('type="submit" disabled>')
        ->and($ready)->toContain('type="submit">Download and install')
        ->toContain('<p class="step__status" role="status" hidden>Croon is being downloaded, verified, and unpacked.')
        ->toContain('button.disabled=true')
        ->and(str_contains($ready, '<li class="requirements__item requirements__item--failed">'))->toBeFalse()
        ->and(str_contains($ready, 'role="alert"'))->toBeFalse();
});

it('reads the feed and resolves its links', function (): void {
    expect(parse_feed('{"product":"croon","latest":{"version":"1.0.0","manifest":"croon-1.0.0.json","archive":"https://cdn.example/croon-1.0.0.zip"}}', 'https://updates.example.com/croon/stable.json'))->toBe([
        'version' => '1.0.0',
        'manifest' => 'https://updates.example.com/croon/croon-1.0.0.json',
        'archive' => 'https://cdn.example/croon-1.0.0.zip',
    ])
        ->and(installerError(fn() => parse_feed('{}', 'https://updates.example.com/stable.json')))->toContain('does not name a release')
        ->and(installerError(fn() => parse_feed('{"product":"croon","latest":{"version":"1","manifest":"ftp://x","archive":"a"}}', 'https://u.example/f.json')))->toContain('cannot be fetched');
});

it('verifies the same signed manifests as the updater', function (): void {
    $release = webRelease();
    $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
    $manifest = verify_manifest($release->envelope, decode_keys([base64_encode($release->publicKey), 'REPLACE-WITH-THE-RELEASE-PUBLIC-KEY']));

    expect($manifest['version'])->toBe('1.0.0')
        ->and($manifest['files'])->toBe($release->manifest->files)
        ->and(installerError(fn() => verify_manifest($release->envelope, [$other])))->toContain('not signed by Croon')
        ->and(installerError(fn() => verify_manifest($release->envelope, [])))->toContain('trusts no release key')
        ->and(installerError(fn() => verify_manifest(str_replace('1.0.0', '1.0.1', $release->envelope), [$release->publicKey])))->toContain('not signed by Croon');
});

it('only writes plain paths inside its folder', function (string $path, bool $safe): void {
    expect(is_safe_path($path))->toBe($safe);
})->with([
    ['index.php', true],
    ['vendor/symfony/routing/Route.php', true],
    ['.htaccess', true],
    ['../index.php', false],
    ['src/../../x.php', false],
    ['/etc/passwd', false],
    ['src//x.php', false],
    ['src\\x.php', false],
]);

it('stops when the folder already holds files of the release', function (): void {
    $release = webRelease();
    $folder = TemporaryInstallation::create()->root;

    expect(conflicts($folder, $release->manifest->files))->toBe([]);

    mkdir($folder . '/src');

    expect(conflicts($folder, $release->manifest->files))->toBe(['src']);
});

it('checks every unpacked file against the manifest', function (): void {
    $release = webRelease();
    $target = TemporaryInstallation::create()->storage('unpacked');
    mkdir($target);
    unpack_archive($release->archive, $target);
    verify_files($target . '/croon', $release->manifest->files);
    file_put_contents($target . '/croon/index.php', '<?php // changed');

    expect(installerError(fn() => verify_files($target . '/croon', $release->manifest->files)))->toContain('index.php');
});

it('downloads, verifies, and unpacks the latest release in place', function (): void {
    $release = webRelease();
    $served = dirname($release->archive);
    file_put_contents($served . '/stable.json', $release->feed());
    file_put_contents($served . '/croon-1.0.0.json', $release->envelope);
    $port = random_int(20_000, 40_000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $served], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $folder = TemporaryInstallation::create()->storage('site');
    mkdir($folder);

    try {
        $feed = 'http://127.0.0.1:' . $port . '/stable.json';

        // Asked with curl, which fails without a warning until the server listens.
        for ($try = 0; $try < 50 && ! is_string(curl_exec(curlHandle($feed))); $try++) {
            usleep(50_000);
        }

        $wrongKey = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

        expect(installerError(fn() => install($folder, $feed, [$wrongKey])))->toContain('not signed by Croon')
            ->and(scandir($folder))->toBe(['.', '..'])
            ->and(install($folder, $feed, [$release->publicKey]))->toBe('1.0.0')
            ->and(file_get_contents($folder . '/src/Application.php'))->toBe("<?php // application\n")
            ->and(array_values(array_diff(scandir($folder) ?: [], ['.', '..'])))->toBe(['.htaccess', 'index.php', 'src'])
            ->and(installerError(fn() => install($folder, $feed, [$release->publicKey])))->toContain('already holds');
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
});

/**
 * A complete package in `$folder`, as Croon makes one, carrying `$release`
 * when given.
 */
function webPackage(string $folder, string $name, ?FakeRelease $release, string $type = 'complete', string $createdAt = '2026-12-11T10:00:00Z'): string
{
    $path = $folder . '/' . $name;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('manifest.json', (string) json_encode(['format' => 1, 'generator' => 'Croon', 'type' => $type, 'createdAt' => $createdAt, 'release' => $release === null ? null : ['version' => $release->manifest->version]]));

    if ($release !== null) {
        $zip->addFromString('release/manifest.json', $release->envelope);
        $zip->addFile($release->archive, 'release/croon.zip');
    }

    $zip->close();

    return $path;
}

it('finds the latest complete package beside it, and the release it carries', function (): void {
    $release = webRelease();
    $folder = TemporaryInstallation::create()->storage('site');
    mkdir($folder);
    file_put_contents($folder . '/other.zip', 'not a zip');
    webPackage($folder, 'project.zip', $release, 'project', '2026-12-11T12:00:00Z');
    webPackage($folder, 'older.zip', null, 'complete', '2026-12-10T10:00:00Z');
    $latest = webPackage($folder, 'latest.zip', $release);

    expect(find_package($folder))->toBe(['path' => $latest, 'release' => $release->envelope])
        ->and(find_package(TemporaryInstallation::create()->root))->toBeNull();
});

it('installs the release a package carries, without the feed, and moves the package where the installer finds it', function (): void {
    $release = webRelease('1.2.0');
    $folder = TemporaryInstallation::create()->storage('site');
    mkdir($folder);
    webPackage($folder, 'package-20261211-100000-0123456789abcdef0123456789abcdef.zip', $release);
    $wrongKey = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
    $unreachable = 'http://127.0.0.1:1/stable.json';

    expect(installerError(fn() => install($folder, $unreachable, [$wrongKey], find_package($folder))))->toContain('not signed by Croon')
        ->and(install($folder, $unreachable, [$release->publicKey], find_package($folder)))->toBe('1.2.0')
        ->and(file_get_contents($folder . '/src/Application.php'))->toBe("<?php // application\n")
        ->and(glob($folder . '/*.zip'))->toBe([])
        ->and(scandir($folder . '/storage/packages'))->toBe(['.', '..', 'package-20261211-100000-0123456789abcdef0123456789abcdef.zip']);
});

it('says on its page that it installs from the package beside it, never naming it', function (): void {
    $requirements = requirements('8.3.0', ['zip', 'sodium'], true, true, '8.3.0');

    $carried = page($requirements, '', ['path' => '/site/package-secret.zip', 'release' => 'signed']);
    $downloaded = page($requirements, '', ['path' => '/site/package-secret.zip', 'release' => null]);

    expect($carried)->toContain('the package beside it carries')->toContain('>Install</button>')
        ->and($downloaded)->toContain('restores the package uploaded beside it')->toContain('Download and install')
        // Until it is moved, the package's name is what keeps it from being downloaded.
        ->and(str_contains($carried . $downloaded, 'package-secret'))->toBeFalse();
});

it('puts back what it moved when an entry cannot be moved into place', function (): void {
    $root = TemporaryInstallation::create()->storage('move');
    mkdir($root . '/from/src', 0777, true);
    mkdir($root . '/site/src', 0777, true);
    file_put_contents($root . '/from/.htaccess', 'rules');
    file_put_contents($root . '/from/index.php', 'front');

    expect(installerError(fn() => move_into_place($root . '/from', $root . '/site', ['.htaccess', 'index.php', 'src'])))->toContain('Nothing was installed')
        ->and(scandir($root . '/site'))->toBe(['.', '..', 'src'])
        ->and(scandir($root . '/from'))->toBe(['.', '..', '.htaccess', 'index.php', 'src']);
});

it('stops reading an answer larger than expected', function (): void {
    $folder = TemporaryInstallation::create()->storage('served');
    mkdir($folder);
    file_put_contents($folder . '/big.json', str_repeat('x', 5_000_000));
    $port = random_int(20_000, 40_000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $folder], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    try {
        $url = 'http://127.0.0.1:' . $port . '/big.json';

        for ($try = 0; $try < 50 && ! is_string(curl_exec(curlHandle($url))); $try++) {
            usleep(50_000);
        }

        expect(installerError(fn() => CroonWebInstaller\download($url)))->toContain('larger than expected');
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
});

it('parses on PHP 7.4: no syntax from PHP 8', function (): void {
    $tokens = token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/web-installer/install.php'));
    $code = array_values(array_filter($tokens, static fn(array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $text = static fn(array|string $token): string => is_string($token) ? $token : (is_string($token[1]) ? $token[1] : '');
    $found = [];

    foreach ($code as $index => $token) {
        $previous = $code[$index - 1] ?? '';
        $next = $code[$index + 1] ?? '';

        if (is_array($token) && in_array($token[0], [T_MATCH, T_NULLSAFE_OBJECT_OPERATOR, T_ATTRIBUTE, T_READONLY, T_ENUM], true)) {
            $found[] = $token[1];
        }

        // Functions PHP 8 added, and the types it added.
        if (is_array($token) && $token[0] === T_STRING && in_array(strtolower($token[1]), ['str_contains', 'str_starts_with', 'str_ends_with', 'array_is_list', 'get_debug_type', 'fdiv', 'mixed', 'never'], true)) {
            $found[] = $token[1];
        }

        // A union type, such as `string|int $value` (not `A_FLAG | B_FLAG`).
        $type = static fn(array|string $part): bool => is_array($part) && in_array($part[0], [T_STRING, T_ARRAY, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && is_string($part[1]) && $part[1] !== strtoupper($part[1]);

        if ($token === '|' && $type($previous) && $type($next)) {
            $found[] = 'union type';
        }

        // `catch (Type)` without a variable.
        if (is_array($token) && $token[0] === T_CATCH) {
            $close = array_search(')', array_slice($code, $index, 8, true), true);

            if (is_int($close) && is_array($code[$close - 1]) && $code[$close - 1][0] !== T_VARIABLE) {
                $found[] = 'catch without variable';
            }
        }

        // A trailing comma in a parameter list, or a named argument.
        if ($token === ',' && $next === ')') {
            $depth = 0;

            for ($back = $index; $back >= 0; $back--) {
                $depth += $code[$back] === ')' ? 1 : ($code[$back] === '(' ? -1 : 0);

                if ($depth < 0) {
                    $before = $code[$back - 1] ?? '';
                    $function = $code[$back - 2] ?? '';

                    if ((is_array($before) && in_array($before[0], [T_FUNCTION, T_FN], true)) || (is_array($function) && $function[0] === T_FUNCTION)) {
                        $found[] = 'trailing comma in parameters';
                    }

                    break;
                }
            }
        }

        if (is_array($token) && $token[0] === T_STRING && $next === ':' && in_array($text($previous), ['(', ','], true)) {
            $found[] = 'named argument ' . $token[1];
        }
    }

    expect($found)->toBe([]);
});
