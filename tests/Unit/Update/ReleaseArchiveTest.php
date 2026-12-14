<?php

declare(strict_types=1);

use Croon\Jobs\BatchLimits;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\ReleaseArchive;
use Croon\Update\ReleaseManifest;
use Croon\Update\UpdateFailed;

/**
 * Extracts an archive of `$entries` (name => contents) whose own hash
 * matches its manifest, listing `$listed` (path => contents), as if both
 * were signed; returns why it was refused, or `none`.
 *
 * @param  array<mixed>  $entries
 * @param  array<mixed>  $listed
 * @param  array<mixed>  $links  entries stored as symbolic links
 */
function extractCrafted(array $entries, array $listed, array $links = []): string
{
    $entries = array_filter(array_filter($entries, is_string(...)), is_string(...), ARRAY_FILTER_USE_KEY);
    $listed = array_filter(array_filter($listed, is_string(...)), is_string(...), ARRAY_FILTER_USE_KEY);

    $folder = TemporaryInstallation::create()->storage();
    $archive = $folder . '/crafted.zip';
    $zip = new ZipArchive();
    $zip->open($archive, ZipArchive::CREATE);

    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);

        if (in_array($name, $links, true)) {
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0o120777 << 16));
        }
    }

    $zip->close();
    $manifest = new ReleaseManifest(
        version: '1.0.0',
        released: '2026-11-17',
        php: '8.3.0',
        extensions: [],
        archiveFile: 'crafted.zip',
        archiveBytes: (int) filesize($archive),
        archiveSha256: (string) hash_file('sha256', $archive),
        notes: null,
        files: array_map(static fn(string $contents): array => [hash('sha256', $contents), strlen($contents)], $listed),
    );
    $release = new ReleaseArchive($archive, $manifest);

    try {
        $release->verify();
        $release->extract($folder . '/staging', 0, new BatchLimits());
        $release->verifyStaged($folder . '/staging');
    } catch (UpdateFailed $exception) {
        return $exception->reason;
    }

    return 'none';
}

it('extracts an archive that matches its manifest', function (): void {
    expect(extractCrafted(['croon/index.php' => 'a', 'croon/src/A.php' => 'b'], ['index.php' => 'a', 'src/A.php' => 'b']))->toBe('none');
});

it('refuses entries the manifest does not vouch for, even when the archive matches its hash', function (array $entries, array $listed, array $links = []): void {
    expect(extractCrafted($entries, $listed, $links))->toBe('archive_mismatch');
})->with([
    'outside the release folder' => [['croon/index.php' => 'a', 'other/x.php' => 'b'], ['index.php' => 'a']],
    'an unlisted file' => [['croon/index.php' => 'a', 'croon/extra.php' => 'b'], ['index.php' => 'a']],
    'a climbing path' => [['croon/index.php' => 'a', 'croon/../config.php' => 'b'], ['index.php' => 'a']],
    'larger than listed' => [['croon/index.php' => 'aaaa'], ['index.php' => 'a']],
    'other contents' => [['croon/index.php' => 'b'], ['index.php' => 'a']],
    'a missing file' => [['croon/index.php' => 'a'], ['index.php' => 'a', 'src/A.php' => 'b']],
    'a symbolic link' => [['croon/index.php' => 'a', 'croon/link.php' => '/etc/passwd'], ['index.php' => 'a', 'link.php' => '/etc/passwd'], ['croon/link.php']],
]);
