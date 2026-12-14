<?php

declare(strict_types=1);

use Croon\Backups\ZipProgress;
use Croon\Backups\ZipWriter;
use Croon\Packages\PackageManifest;
use Croon\Packages\PackageReader;
use Croon\Packages\PackageRefused;
use Croon\Packages\PackageType;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * Writes a package with `$entries` and a manifest listing them.
 *
 * @param  array<string, string>  $entries
 */
function readerPackage(array $entries): string
{
    $path = TemporaryInstallation::create()->storage('package.zip');
    $zip = ZipWriter::open($path, new ZipProgress());
    $files = [];

    foreach ($entries as $name => $contents) {
        $files[] = $zip->addString($name, $contents, time());
    }

    $manifest = new PackageManifest(
        '019a8b7c-0000-7000-8000-000000000009',
        PackageType::Content,
        '2026-11-22T10:00:00Z',
        '0.2.4',
        ['installationId' => '019a8b7c-0000-7000-8000-000000000000', 'name' => 'Croon', 'environment' => 'development'],
        null,
        ['php' => '8.3.0', 'extensions' => ['dom']],
        ['project' => false, 'content' => true, 'media' => false, 'personalData' => false, 'users' => false, 'secrets' => false],
        null,
        [],
        [],
        [],
        $files,
    );
    $zip->addString(PackageManifest::FILE, $manifest->toJson(), time());
    $zip->finish();

    return $path;
}

it('reads a JSON Lines entry a page at a time, from the offset a page ended at', function (): void {
    $lines = implode('', array_map(static fn(int $index): string => json_encode(['n' => $index, 'text' => str_repeat('é', $index * 50)]) . "\n", range(1, 9)));
    $reader = PackageReader::open(readerPackage(['content/records/news.jsonl' => $lines, 'content/empty.jsonl' => '']));
    $read = [];
    $offset = 0;

    do {
        $page = $reader->lines('content/records/news.jsonl', $offset, 4);
        $read = [...$read, ...array_column(array_column($page['lines'], 'data'), 'n')];
        $offset = $page['lines'] === [] ? $offset : end($page['lines'])['end'];
    } while (! $page['done']);

    expect($read)->toBe(range(1, 9))
        ->and($reader->lines('content/empty.jsonl', 0, 4))->toBe(['lines' => [], 'done' => true])
        ->and(fn() => $reader->lines('content/missing.jsonl', 0, 4))->toThrow(PackageRefused::class);
});

it('refuses entries that are not JSON Lines, and archives that are not packages', function (): void {
    $reader = PackageReader::open(readerPackage(['content/assets.jsonl' => "{\"id\": 1}\n{\"cut\":"]));
    $junk = TemporaryInstallation::create()->storage('junk.zip');
    file_put_contents($junk, 'not an archive');

    expect(fn() => $reader->lines('content/assets.jsonl', 0, 10))->toThrow(PackageRefused::class)
        ->and(fn() => PackageReader::open($junk))->toThrow(PackageRefused::class);
});
