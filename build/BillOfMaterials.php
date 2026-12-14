<?php

declare(strict_types=1);

namespace Croon\Build;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

/**
 * The software bill of materials of a release: the third-party packages it
 * ships, with their versions, Package URLs, and licenses, as a CycloneDX
 * 1.6 document (`sbom.cdx.json` at the root of the package), so customers
 * and their security teams can check what each version contains against
 * vulnerability databases. It is read from what the package ships: the
 * Composer packages installed in its `vendor/`, and the npm packages its
 * panel build compiled in, from the list of modules that build wrote
 * (`panel/bundled-modules.ts`). Used by `bin/write-sbom` and by Croon
 * Pro's package builder; never shipped.
 */
final readonly class BillOfMaterials
{
    /** The file name of the bill of materials inside a package. */
    public const string FILE = 'sbom.cdx.json';

    /** The CycloneDX specification the document follows. */
    public const string SPEC_VERSION = '1.6';

    /** @var list<ThirdPartyPackage> sorted by Package URL, each once */
    public array $packages;

    /**
     * @param  string  $name  the product the release is (`Croon`, `Croon Pro`)
     * @param  list<ThirdPartyPackage>  $packages
     */
    public function __construct(
        public string $name,
        public string $version,
        array $packages,
    ) {
        $byPurl = [];

        foreach ($packages as $package) {
            $byPurl[$package->purl()] = $package;
        }

        ksort($byPurl, SORT_STRING);
        $this->packages = array_values($byPurl);
    }

    /**
     * The Composer packages of a `vendor/composer/installed.json`, those
     * Composer installed for development left out.
     *
     * @return list<ThirdPartyPackage>
     *
     * @throws RuntimeException when the file is not Composer's list
     */
    public static function composerPackages(string $installedJson): array
    {
        $data = self::readJson($installedJson);
        $listed = is_array($data) ? ($data['packages'] ?? null) : null;

        if (! is_array($listed)) {
            throw new RuntimeException("{$installedJson} is not Composer's list of installed packages.");
        }

        $development = is_array($data['dev-package-names'] ?? null) ? $data['dev-package-names'] : [];
        $packages = [];

        foreach ($listed as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;
            $version = is_array($package) ? ($package['version'] ?? null) : null;

            if (! is_string($name) || ! is_string($version) || ! str_contains($name, '/')) {
                throw new RuntimeException("{$installedJson} lists a package without a name or version.");
            }

            if (in_array($name, $development, true)) {
                continue;
            }

            [$vendor, $project] = explode('/', strtolower($name), 2);
            $licenses = array_values(array_filter(is_array($package['license'] ?? null) ? $package['license'] : [], is_string(...)));
            $packages[] = new ThirdPartyPackage(ThirdPartyPackage::COMPOSER, $vendor, $project, $version, self::either($licenses));
        }

        return $packages;
    }

    /**
     * The npm packages that the modules a panel build compiled in belong
     * to, read from each package's `package.json` (`npmPackage()`).
     *
     * @return list<ThirdPartyPackage>
     *
     * @throws RuntimeException when the list is not one of paths, or a package has no name or version
     */
    public static function npmPackages(string $bundledModules): array
    {
        return array_map(self::npmPackage(...), self::npmPackageFolders($bundledModules));
    }

    /**
     * The folders of the npm packages that the modules a panel build
     * compiled in belong to: the folder after the last `node_modules/` of
     * a module's path, and its scope with it, once each.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the list is not one of paths
     */
    public static function npmPackageFolders(string $bundledModules): array
    {
        $modules = self::readJson($bundledModules);

        if (! is_array($modules) || ! array_is_list($modules)) {
            throw new RuntimeException("{$bundledModules} is not a list of bundled modules.");
        }

        $folders = [];

        foreach ($modules as $module) {
            $folder = is_string($module) ? self::packageFolder($module) : null;

            if ($folder !== null) {
                $folders[$folder] = true;
            }
        }

        return array_keys($folders);
    }

    /**
     * The npm package in a folder, from its `package.json`.
     *
     * @throws RuntimeException when the package has no name or version
     */
    public static function npmPackage(string $folder): ThirdPartyPackage
    {
        $manifest = self::readJson($folder . '/package.json');
        $name = is_array($manifest) ? ($manifest['name'] ?? null) : null;
        $version = is_array($manifest) ? ($manifest['version'] ?? null) : null;

        if (! is_array($manifest) || ! is_string($name) || $name === '' || ! is_string($version) || $version === '') {
            throw new RuntimeException("{$folder}/package.json has no name or version.");
        }

        $slash = str_starts_with($name, '@') ? strpos($name, '/') : false;
        $scope = $slash === false ? null : substr($name, 0, $slash);
        $project = $slash === false ? $name : substr($name, $slash + 1);

        return new ThirdPartyPackage(ThirdPartyPackage::NPM, $scope, $project, $version, self::npmLicense($manifest));
    }

    /**
     * The folder of the package a module belongs to, or null for a module
     * outside `node_modules/`.
     */
    public static function packageFolder(string $module): ?string
    {
        $path = str_replace('\\', '/', $module);
        $at = strrpos($path, '/node_modules/');

        if ($at === false) {
            return null;
        }

        $segments = explode('/', substr($path, $at + strlen('/node_modules/')));
        $length = str_starts_with($segments[0], '@') ? 2 : 1;

        if (count($segments) < $length || in_array('', array_slice($segments, 0, $length), true)) {
            return null;
        }

        return substr($path, 0, $at) . '/node_modules/' . implode('/', array_slice($segments, 0, $length));
    }

    /**
     * A random serial number for a new document, as CycloneDX requires:
     * a version 4 UUID URN.
     */
    public static function serialNumber(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return 'urn:uuid:' . vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * The CycloneDX JSON document. Only the serial number and the
     * timestamp change between two builds of the same release.
     */
    public function toJson(string $serialNumber, DateTimeImmutable $timestamp): string
    {
        $document = [
            '$schema' => 'http://cyclonedx.org/schema/bom-' . self::SPEC_VERSION . '.schema.json',
            'bomFormat' => 'CycloneDX',
            'specVersion' => self::SPEC_VERSION,
            'serialNumber' => $serialNumber,
            'version' => 1,
            'metadata' => [
                'timestamp' => $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'component' => [
                    'type' => 'application',
                    'bom-ref' => strtolower(str_replace(' ', '-', $this->name)) . '@' . $this->version,
                    'name' => $this->name,
                    'version' => $this->version,
                ],
            ],
            'components' => array_map(static fn(ThirdPartyPackage $package): array => $package->toComponent(), $this->packages),
        ];

        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Composer's licenses of a package, any of which applies, as one SPDX
     * expression, or null when it declares none.
     *
     * @param  list<string>  $licenses
     */
    private static function either(array $licenses): ?string
    {
        if (count($licenses) < 2) {
            return $licenses[0] ?? null;
        }

        return implode(' OR ', array_map(static fn(string $license): string => str_contains($license, ' ') ? "({$license})" : $license, $licenses));
    }

    /**
     * The license an npm package declares: `license`, an SPDX expression,
     * or, in older packages, `{"type": ...}` or a list of them, any of
     * which applies.
     *
     * @param  array<mixed>  $manifest
     */
    private static function npmLicense(array $manifest): ?string
    {
        $declared = $manifest['license'] ?? $manifest['licenses'] ?? null;
        $declared = is_array($declared) && ! array_is_list($declared) ? [$declared] : $declared;

        if (is_string($declared)) {
            return $declared === '' ? null : $declared;
        }

        $types = array_map(static fn(mixed $entry): mixed => is_array($entry) ? ($entry['type'] ?? null) : $entry, is_array($declared) ? $declared : []);

        return self::either(array_values(array_filter($types, static fn(mixed $type): bool => is_string($type) && $type !== '')));
    }

    /**
     * @throws RuntimeException when the file cannot be read or is no JSON
     */
    private static function readJson(string $file): mixed
    {
        $contents = is_file($file) ? file_get_contents($file) : false;

        if ($contents === false) {
            throw new RuntimeException("{$file} cannot be read.");
        }

        try {
            return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException("{$file} is not JSON.");
        }
    }
}
