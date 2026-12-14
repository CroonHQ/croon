<?php

declare(strict_types=1);

use Croon\Build\BillOfMaterials;
use Croon\Build\ThirdPartyPackage;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * Writes `$files` (path => JSON value) under a new folder and returns it.
 *
 * @param  array<string, mixed>  $files
 */
function billFolder(array $files): string
{
    $folder = TemporaryInstallation::create()->storage('bill');

    foreach ($files as $path => $value) {
        if (! is_dir(dirname($folder . '/' . $path))) {
            mkdir(dirname($folder . '/' . $path), 0777, true);
        }

        file_put_contents($folder . '/' . $path, json_encode($value, JSON_THROW_ON_ERROR));
    }

    return $folder;
}

/**
 * A panel build's modules, as `panel/bundled-modules.ts` lists them, in a
 * pnpm `node_modules/` with the packages they belong to.
 *
 * @return array{string, string} the folder and the list's file
 */
function bundledModules(): array
{
    $store = 'node_modules/.pnpm/@tiptap+core@3.32.2/node_modules/';
    $folder = billFolder([
        $store . '@tiptap/core/package.json' => ['name' => '@tiptap/core', 'version' => '3.32.2', 'license' => 'MIT'],
        'node_modules/.pnpm/dompurify@3.4.18/node_modules/dompurify/package.json' => ['name' => 'dompurify', 'version' => '3.4.18', 'license' => '(MPL-2.0 OR Apache-2.0)'],
        'node_modules/old/package.json' => ['name' => 'old', 'version' => '1.0.0', 'licenses' => [['type' => 'MIT'], ['type' => 'Apache-2.0']]],
        'node_modules/typed/package.json' => ['name' => 'typed', 'version' => '2.0.0', 'license' => ['type' => 'ISC']],
    ]);
    file_put_contents($folder . '/modules.json', json_encode([
        $folder . '/' . $store . '@tiptap/core/dist/index.js',
        $folder . '/' . $store . '@tiptap/core/dist/style.css',
        $folder . '/node_modules/.pnpm/dompurify@3.4.18/node_modules/dompurify/dist/purify.es.mjs',
        $folder . '/node_modules/old/index.js',
        $folder . '/node_modules/typed/lib/index.js',
        $folder . '/panel/src/main.ts',
    ], JSON_THROW_ON_ERROR));

    return [$folder, $folder . '/modules.json'];
}

it('names packages by Package URLs with each part percent-encoded', function (): void {
    expect((new ThirdPartyPackage(ThirdPartyPackage::COMPOSER, 'symfony', 'routing', 'v7.4.1', 'MIT'))->purl())->toBe('pkg:composer/symfony/routing@v7.4.1')
        ->and((new ThirdPartyPackage(ThirdPartyPackage::NPM, '@tiptap', 'core', '3.32.2', 'MIT'))->purl())->toBe('pkg:npm/%40tiptap/core@3.32.2')
        ->and((new ThirdPartyPackage(ThirdPartyPackage::NPM, null, 'vue', '3.5.0+build.1', 'MIT'))->purl())->toBe('pkg:npm/vue@3.5.0%2Bbuild.1');
});

it('writes a license as an SPDX identifier, an expression, or a name', function (?string $license, array $expected): void {
    $component = (new ThirdPartyPackage(ThirdPartyPackage::NPM, null, 'any', '1.0.0', $license))->toComponent();

    expect($component['licenses'] ?? [])->toBe($expected);
})->with([
    'identifier' => ['OFL-1.1', [['license' => ['id' => 'OFL-1.1']]]],
    'expression' => ['MIT OR Apache-2.0', [['expression' => 'MIT OR Apache-2.0']]],
    'parenthesized expression' => ['(MPL-2.0 OR Apache-2.0)', [['expression' => '(MPL-2.0 OR Apache-2.0)']]],
    'exception' => ['GPL-2.0-only WITH Classpath-exception-2.0', [['expression' => 'GPL-2.0-only WITH Classpath-exception-2.0']]],
    'not an SPDX identifier' => ['proprietary', [['license' => ['name' => 'proprietary']]]],
    'a text' => ['SEE LICENSE IN LICENSE.md', [['license' => ['name' => 'SEE LICENSE IN LICENSE.md']]]],
    'none' => [null, []],
]);

it('reads the Composer packages of an installed.json, without those for development', function (): void {
    $folder = billFolder(['installed.json' => [
        'packages' => [
            ['name' => 'Symfony/Routing', 'version' => 'v7.4.1', 'license' => ['MIT']],
            ['name' => 'acme/dual', 'version' => '2.0.0', 'license' => ['LGPL-2.1-only', 'GPL-3.0-or-later']],
            ['name' => 'acme/unlicensed', 'version' => 'dev-main'],
            ['name' => 'pestphp/pest', 'version' => 'v4.7.0', 'license' => ['MIT']],
        ],
        'dev' => true,
        'dev-package-names' => ['pestphp/pest'],
    ]]);

    $packages = BillOfMaterials::composerPackages($folder . '/installed.json');

    expect(array_map(static fn(ThirdPartyPackage $package): array => [$package->purl(), $package->license], $packages))->toBe([
        ['pkg:composer/symfony/routing@v7.4.1', 'MIT'],
        ['pkg:composer/acme/dual@2.0.0', 'LGPL-2.1-only OR GPL-3.0-or-later'],
        ['pkg:composer/acme/unlicensed@dev-main', null],
    ]);
});

it('reads the npm packages of the modules a panel build compiled in, from their package.json', function (): void {
    [, $modules] = bundledModules();

    $packages = BillOfMaterials::npmPackages($modules);

    expect(array_map(static fn(ThirdPartyPackage $package): array => [$package->group, $package->name, $package->version, $package->license], $packages))->toBe([
        ['@tiptap', 'core', '3.32.2', 'MIT'],
        [null, 'dompurify', '3.4.18', '(MPL-2.0 OR Apache-2.0)'],
        [null, 'old', '1.0.0', 'MIT OR Apache-2.0'],
        [null, 'typed', '2.0.0', 'ISC'],
    ]);
});

it('finds the package folder of a module after its last node_modules', function (string $module, ?string $folder): void {
    expect(BillOfMaterials::packageFolder($module))->toBe($folder);
})->with([
    'scoped' => ['/a/node_modules/.pnpm/x@1/node_modules/@scope/name/dist/x.js', '/a/node_modules/.pnpm/x@1/node_modules/@scope/name'],
    'unscoped' => ['/a/node_modules/vue/dist/vue.mjs', '/a/node_modules/vue'],
    'Windows' => ['C:\\a\\node_modules\\vue\\index.js', 'C:/a/node_modules/vue'],
    'own code' => ['/a/panel/src/main.ts', null],
    'a scope alone' => ['/a/node_modules/@scope', null],
]);

it('lists each package once, sorted by Package URL, under the product it describes', function (): void {
    $bill = new BillOfMaterials('Croon', '1.2.0', [
        new ThirdPartyPackage(ThirdPartyPackage::NPM, null, 'vue', '3.5.45', 'MIT'),
        new ThirdPartyPackage(ThirdPartyPackage::COMPOSER, 'symfony', 'routing', 'v7.4.1', 'MIT'),
        new ThirdPartyPackage(ThirdPartyPackage::NPM, '@tiptap', 'core', '3.32.2', 'MIT'),
        new ThirdPartyPackage(ThirdPartyPackage::NPM, null, 'vue', '3.5.45', 'MIT'),
    ]);

    $document = json_decode($bill->toJson('urn:uuid:3e671687-395b-41f5-a30f-a58921a69b79', new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('Europe/Madrid'))), true);

    expect($document)->toMatchArray([
        'bomFormat' => 'CycloneDX',
        'specVersion' => '1.6',
        'serialNumber' => 'urn:uuid:3e671687-395b-41f5-a30f-a58921a69b79',
        'version' => 1,
        'metadata' => [
            'timestamp' => '2026-12-08T09:00:00Z',
            'component' => ['type' => 'application', 'bom-ref' => 'croon@1.2.0', 'name' => 'Croon', 'version' => '1.2.0'],
        ],
    ])
        ->and(array_column(is_array($document) && is_array($document['components'] ?? null) ? $document['components'] : [], 'purl'))->toBe([
            'pkg:composer/symfony/routing@v7.4.1',
            'pkg:npm/%40tiptap/core@3.32.2',
            'pkg:npm/vue@3.5.45',
        ])
        ->and($document)->toHaveKey('components.1', [
            'type' => 'library',
            'bom-ref' => 'pkg:npm/%40tiptap/core@3.32.2',
            'group' => '@tiptap',
            'name' => 'core',
            'version' => '3.32.2',
            'licenses' => [['license' => ['id' => 'MIT']]],
            'purl' => 'pkg:npm/%40tiptap/core@3.32.2',
        ]);
});

it('gives every document a new version 4 UUID', function (): void {
    expect(BillOfMaterials::serialNumber())->toMatch('/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(BillOfMaterials::serialNumber())->not->toBe(BillOfMaterials::serialNumber());
});

it('refuses lists that are not what Composer and the panel build write', function (): void {
    $folder = billFolder([
        'not-composer.json' => ['name' => 'acme/x'],
        'nameless.json' => ['packages' => [['version' => '1.0.0']]],
        'not-a-list.json' => ['a' => 'b'],
        'node_modules/broken/package.json' => ['name' => 'broken'],
    ]);
    file_put_contents($folder . '/modules.json', json_encode([$folder . '/node_modules/broken/index.js'], JSON_THROW_ON_ERROR));

    expect(static fn() => BillOfMaterials::composerPackages($folder . '/not-composer.json'))->toThrow(RuntimeException::class, 'not Composer')
        ->and(static fn() => BillOfMaterials::composerPackages($folder . '/nameless.json'))->toThrow(RuntimeException::class, 'without a name')
        ->and(static fn() => BillOfMaterials::composerPackages($folder . '/missing.json'))->toThrow(RuntimeException::class, 'cannot be read')
        ->and(static fn() => BillOfMaterials::npmPackages($folder . '/not-a-list.json'))->toThrow(RuntimeException::class, 'not a list')
        ->and(static fn() => BillOfMaterials::npmPackages($folder . '/modules.json'))->toThrow(RuntimeException::class, 'no name or version');
});

it('writes the bill of materials of a package with bin/write-sbom', function (): void {
    [$folder, $modules] = bundledModules();
    file_put_contents($folder . '/installed.json', json_encode(['packages' => [['name' => 'symfony/routing', 'version' => 'v7.4.1', 'license' => ['MIT']]], 'dev' => false, 'dev-package-names' => []], JSON_THROW_ON_ERROR));
    $output = $folder . '/' . BillOfMaterials::FILE;

    exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__, 3) . '/bin/write-sbom', '--composer', $folder . '/installed.json', '--modules', $modules, 'Croon', '1.2.0', $output])) . ' 2>&1', $printed, $code);
    $document = json_decode((string) file_get_contents($output), true);
    exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__, 3) . '/bin/write-sbom', 'Croon'])) . ' 2>&1', $usage, $usageCode);

    expect($code)->toBe(0)
        ->and($printed)->toBe(['sbom.cdx.json: 5 packages'])
        ->and($document)->toHaveKey('metadata.component.version', '1.2.0')
        ->and($document)->toHaveKey('components.4.purl', 'pkg:npm/typed@2.0.0')
        ->and($document)->not->toHaveKey('components.5')
        ->and($usageCode)->toBe(2)
        ->and($usage[0] ?? '')->toStartWith('Usage: bin/write-sbom');
});
