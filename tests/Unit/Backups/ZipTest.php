<?php

declare(strict_types=1);

use Croon\Backups\BackupFailed;
use Croon\Backups\ZipProgress;
use Croon\Backups\ZipReader;
use Croon\Backups\ZipWriter;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * A fresh path for an archive in a temporary installation's storage.
 */
function archivePath(): string
{
    return TemporaryInstallation::create()->storage('test.zip');
}

/**
 * @return array<string, string>
 */
function zipArchiveEntries(string $path): array
{
    $zip = new ZipArchive();
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }

    $zip->close();

    return $entries;
}

it('writes archives that ZIP readers open, across batches', function (): void {
    $path = archivePath();
    $source = dirname($path) . '/source.bin';
    file_put_contents($source, random_bytes(3_000_000));

    $writer = ZipWriter::open($path, new ZipProgress());
    $first = $writer->addString('notes/café.txt', "Hola\n", 1_763_300_000);
    $progress = $writer->progress();
    $writer->close();

    // The next batch appends; one that failed after it wrote is cut off.
    file_put_contents($path, 'a batch that never saved', FILE_APPEND);
    $writer = ZipWriter::open($path, $progress);
    $second = $writer->addFile('data/source.bin', $source);
    $writer->finish();

    $entries = zipArchiveEntries($path);

    expect(array_keys($entries))->toBe(['notes/café.txt', 'data/source.bin'])
        ->and($entries['notes/café.txt'])->toBe("Hola\n")
        ->and($entries['data/source.bin'])->toBe(file_get_contents($source))
        ->and($first->sha256)->toBe(hash('sha256', "Hola\n"))
        ->and($second->size)->toBe(3_000_000)
        ->and($second->sha256)->toBe(hash_file('sha256', $source));

    $reader = ZipReader::open($path);
    $read = $reader->entries();

    expect(array_keys($read))->toBe(['notes/café.txt', 'data/source.bin'])
        ->and($reader->contents($read['data/source.bin']))->toBe(file_get_contents($source))
        ->and($read['notes/café.txt']->crc)->toBe(crc32("Hola\n"));
    $reader->close();
});

it('writes ZIP64 end records when the entries outnumber a 16-bit count', function (): void {
    $path = archivePath();
    $writer = ZipWriter::open($path, new ZipProgress());

    for ($index = 0; $index < 65_536; $index++) {
        $writer->addString("f/{$index}", '', 1_763_300_000);
    }

    $writer->finish();
    $zip = new ZipArchive();
    $reader = ZipReader::open($path);

    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue()
        ->and($zip->numFiles)->toBe(65_536)
        ->and(count($reader->entries()))->toBe(65_536)
        ->and(substr((string) file_get_contents($path), -98, 4))->toBe("PK\x06\x06");
    $zip->close();
    $reader->close();
});

it('refuses to read an archive without its end record', function (): void {
    $path = archivePath();
    $writer = ZipWriter::open($path, new ZipProgress());
    $writer->addString('a.txt', 'a', 1_763_300_000);
    $writer->close();

    expect(fn() => ZipReader::open($path))->toThrow(BackupFailed::class, 'The archive has no end record: it is incomplete.');
});

it('refuses to continue an archive shorter than the work saved', function (): void {
    $path = archivePath();
    $writer = ZipWriter::open($path, new ZipProgress());
    $writer->addString('a.txt', 'a', 1_763_300_000);
    $progress = $writer->progress();
    $writer->close();
    file_put_contents($path, 'cut');

    expect(fn() => ZipWriter::open($path, $progress))->toThrow(BackupFailed::class);
});
