<?php

declare(strict_types=1);

use Croon\Schema\Seeders\Seeder;
use Croon\Schema\Seeders\SeederFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Validation\ValidationFailed;

const SEEDER_ID = '019a8b7c-4d2e-7f00-8a11-3c5e7b9d0f12';
const SEEDER_ASSET = '019a8b7c-1111-7000-8000-000000000001';

/**
 * A valid seeder file's data, with `$overrides`.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function seederData(array $overrides = []): array
{
    return $overrides + [
        'id' => SEEDER_ID,
        'modelId' => 'm_k2v8x0q4z1ab',
        'status' => 'published',
        'locales' => ['ca', 'en'],
        'position' => 2048,
        'values' => ['f_p9r3t6w2y5cd' => ['ca' => 'Contacte']],
        'assets' => [seederAsset()],
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function seederAsset(array $overrides = []): array
{
    return $overrides + [
        'id' => SEEDER_ASSET,
        'file' => 'assets/' . SEEDER_ASSET . '/office.jpg',
        'name' => 'Office.JPG',
        'alt' => ['ca' => "L'oficina"],
        'title' => [],
        'focalPoint' => ['x' => 0.5, 'y' => 0.3],
        'folder' => ['Pages'],
    ];
}

/**
 * The errors reading `$data` as `seeders/page/{SEEDER_ID}.json` gives, or none.
 *
 * @return array<string, string>
 */
function seederErrors(mixed $data, string $file = 'seeders/page/' . SEEDER_ID . '.json'): array
{
    try {
        Seeder::read($data, $file);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

it('reads a seeder file and writes it back the same', function (): void {
    $seeder = Seeder::read(seederData(), 'seeders/page/' . SEEDER_ID . '.json');

    expect($seeder->published)->toBeTrue()
        ->and($seeder->locales)->toBe(['ca', 'en'])
        ->and($seeder->assets[0]->folder)->toBe(['Pages'])
        ->and(json_decode((string) json_encode($seeder), true))->toBe(seederData());
});

it('refuses keys it does not know, in the seeder and in its assets', function (): void {
    expect(seederErrors(seederData(['slug' => 'contact'])))->toBe(['slug' => 'unknown'])
        ->and(seederErrors(seederData(['assets' => [seederAsset(['caption' => 'x'])]])))->toBe(['assets.0.caption' => 'unknown']);
});

it('keeps the sample mark of a record, written only when it has it', function (): void {
    $file = 'seeders/page/' . SEEDER_ID . '.json';
    $sample = Seeder::read(seederData(['sample' => true]), $file);

    expect($sample->sample)->toBeTrue()
        ->and(array_keys((array) json_decode((string) json_encode($sample), true)))->toBe(['id', 'modelId', 'status', 'locales', 'position', 'sample', 'values', 'assets'])
        ->and(Seeder::read(seederData(), $file)->sample)->toBeFalse()
        ->and(Seeder::read(seederData(['sample' => false]), $file)->jsonSerialize())->not->toHaveKey('sample')
        ->and(seederErrors(seederData(['sample' => 'yes'])))->toBe(['sample' => 'invalid']);
});

it('keeps the sample mark of an asset, written only when it has it', function (): void {
    $file = 'seeders/page/' . SEEDER_ID . '.json';
    $data = seederData();
    $assets = is_array($data['assets'] ?? null) ? $data['assets'] : [];
    $asset = is_array($assets[0] ?? null) ? $assets[0] : [];
    $with = static fn(mixed $sample): array => array_replace($data, ['assets' => [$asset + ['sample' => $sample]]]);
    $sample = Seeder::read($with(true), $file);

    expect($sample->assets[0]->sample)->toBeTrue()
        ->and(json_decode((string) json_encode($sample), true))->toBe($with(true))
        ->and(Seeder::read($data, $file)->assets[0]->sample)->toBeFalse()
        ->and(seederErrors($with('yes')))->toBe(['assets.0.sample' => 'invalid']);
});

it('needs the file to be named after the record', function (): void {
    expect(seederErrors(seederData(), 'seeders/page/019a8b7c-0000-7000-8000-000000000000.json'))->toBe(['id' => 'file_name_mismatch'])
        ->and(seederErrors(seederData(['id' => 'contact'])))->toBe(['id' => 'invalid'])
        ->and(seederErrors(['contact']))->toBe(['id' => 'invalid']);
});

it('refuses a model, status, languages, or position it cannot read', function (): void {
    expect(seederErrors(seederData(['modelId' => 'page'])))->toBe(['modelId' => 'invalid'])
        ->and(seederErrors(seederData(['status' => 'changed'])))->toBe(['status' => 'invalid'])
        ->and(seederErrors(seederData(['locales' => []])))->toBe(['locales' => 'invalid'])
        ->and(seederErrors(seederData(['locales' => ['ca', 'ca']])))->toBe(['locales' => 'invalid'])
        ->and(seederErrors(seederData(['locales' => ['Catalan']])))->toBe(['locales' => 'invalid'])
        ->and(seederErrors(seederData(['position' => '2048'])))->toBe(['position' => 'invalid'])
        ->and(seederErrors(seederData(['locales' => null])))->toBe([]);
});

it('takes only values keyed by field ID', function (): void {
    expect(seederErrors(seederData(['values' => ['title' => 'Contact']])))->toBe(['values' => 'invalid'])
        ->and(seederErrors(seederData(['values' => ['Contact']])))->toBe(['values' => 'invalid'])
        ->and(seederErrors(seederData(['values' => []])))->toBe([]);
});

it('reads asset files only from the asset\'s own folder', function (string $file): void {
    expect(seederErrors(seederData(['assets' => [seederAsset(['file' => $file])]])))->toBe(['assets.0.file' => 'invalid']);
})->with([
    'another asset' => 'assets/019a8b7c-2222-7000-8000-000000000002/office.jpg',
    'a parent folder' => 'assets/' . SEEDER_ASSET . '/../../models/page.json',
    'dots in place of a name' => 'assets/' . SEEDER_ASSET . '/..',
    'a backslash' => 'assets/' . SEEDER_ASSET . '\\..\\config.php',
    'an absolute path' => '/etc/passwd',
    'a nested folder' => 'assets/' . SEEDER_ASSET . '/sub/office.jpg',
    'no file' => 'assets/' . SEEDER_ASSET . '/',
]);

it('refuses asset entries it cannot read', function (): void {
    expect(seederErrors(seederData(['assets' => [seederAsset(['id' => 'photo'])]])))->toBe(['assets.0.id' => 'invalid', 'assets.0.file' => 'invalid'])
        ->and(seederErrors(seederData(['assets' => [seederAsset(['name' => ' ', 'alt' => ['Catalan' => 'x'], 'focalPoint' => ['x' => 2, 'y' => 0], 'folder' => ['']])]])))->toBe([
            'assets.0.name' => 'invalid',
            'assets.0.alt' => 'invalid',
            'assets.0.focalPoint' => 'invalid',
            'assets.0.folder' => 'invalid',
        ])
        ->and(seederErrors(seederData(['assets' => ['office.jpg']])))->toBe(['assets.0' => 'invalid'])
        ->and(seederErrors(seederData(['assets' => ['a' => seederAsset()]])))->toBe(['assets' => 'invalid']);
});

it('refuses a second file for the same record', function (): void {
    $paths = TemporaryInstallation::create();
    mkdir($paths->schema('seeders/page'), recursive: true);
    mkdir($paths->schema('seeders/oldPage'), recursive: true);
    file_put_contents($paths->schema('seeders/page/' . SEEDER_ID . '.json'), json_encode(seederData()));
    file_put_contents($paths->schema('seeders/oldPage/' . SEEDER_ID . '.json'), json_encode(seederData()));

    $read = (new SeederFiles($paths->schema()))->read();

    expect($read['seeders'])->toHaveCount(1)
        ->and($read['errors'])->toBe(['seeders/page/' . SEEDER_ID . '.json: id' => 'taken']);
});
