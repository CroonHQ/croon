<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Application;
use Croon\Backups\ArchivedFile;
use Croon\Update\ReleaseManifest;
use JsonException;
use SensitiveParameter;

/**
 * `manifest.json`, the last entry of every package: its identity
 * (`packageId`, a UUIDv7 of its own, and `type`), when and by which Croon
 * it was made, the installation it comes from (`origin`: its UUID, the
 * project's name, its environment), the hash of the schema that
 * installation had applied, what this version needs to read it
 * (`requirements`: PHP and extensions), what it holds (`contains`), the
 * password box of its private parts when it has any (`encryption`, see
 * `PasswordBox`), how many of each thing it holds (`counts`), the models
 * whose records it carries and those left out as personal data, the
 * signed Croon release it carries to install a new server from (`release`,
 * see `PackageRelease`), and every other entry with its size and SHA-256
 * checksum, as a backup's manifest lists them, so a package is verified
 * before anything is imported.
 *
 * A complete package always has a password: `encryption` then holds the
 * package's own ID sealed with it (`check`), so the installer knows the
 * person installing chose it (`unlockedBy()`) without opening anything
 * else, and the same password seals the people and secrets it carries.
 */
final readonly class PackageManifest
{
    public const string FILE = 'manifest.json';

    public const int FORMAT = 1;

    /** @var array<string, ArchivedFile> the entries listed, by path */
    private array $byPath;

    /**
     * @param  array{installationId: string, name: string, environment: string}  $origin
     * @param  array{php: string, extensions: list<string>}  $requirements
     * @param  array{project: bool, content: bool, media: bool, personalData: bool, users: bool, secrets: bool}  $contains
     * @param  array<string, int>  $counts
     * @param  list<array{id: string, apiKey: string, records: int, fields: list<string>}>  $models  with the IDs of the fields each had
     * @param  list<array{id: string, apiKey: string}>  $excluded  models left out as personal data
     * @param  list<ArchivedFile>  $files
     * @param  string|null  $passwordCheck  the package ID sealed with its password, raw
     * @param  string|null  $release  the version of the Croon release it carries
     */
    public function __construct(
        public string $packageId,
        public PackageType $type,
        public string $createdAt,
        public string $croonVersion,
        public array $origin,
        public ?string $schemaHash,
        public array $requirements,
        public array $contains,
        public ?PasswordBox $encryption,
        public array $counts,
        public array $models,
        public array $excluded,
        public array $files,
        public ?string $passwordCheck = null,
        public ?string $release = null,
    ) {
        $this->byPath = array_column($files, null, 'path');
    }

    /**
     * @throws PackageRefused `package_newer` (with the `version`) when its format is newer than this Croon's; `package_invalid` when it is not a manifest of this format
     */
    public static function parse(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PackageRefused('package_invalid');
        }

        $text = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $format = is_array($data) ? $data['format'] ?? null : null;

        if (is_array($data) && is_int($format) && $format > self::FORMAT) {
            throw new PackageRefused('package_newer', ['version' => $text($data['croonVersion'] ?? null) ?? '?']);
        }

        if (! is_array($data) || $format !== self::FORMAT) {
            throw new PackageRefused('package_invalid');
        }

        $section = static fn(string $key): array => is_array($data[$key] ?? null) ? $data[$key] : [];
        [$origin, $requirements, $contains, $counts] = [$section('origin'), $section('requirements'), $section('contains'), $section('counts')];
        $type = PackageType::tryFrom(is_string($data['type'] ?? null) ? $data['type'] : '');
        $files = [];

        foreach ($section('files') as $file) {
            $files[] = (is_array($file) ? ArchivedFile::fromArray($file) : null) ?? throw new PackageRefused('package_invalid');
        }

        $encryption = is_array($data['encryption'] ?? null) ? PasswordBox::fromArray($data['encryption']) : null;
        $check = is_array($data['encryption'] ?? null) && is_string($data['encryption']['check'] ?? null) ? base64_decode($data['encryption']['check'], true) : false;
        $release = is_array($data['release'] ?? null) ? $text($data['release']['version'] ?? null) : null;
        $flag = static fn(string $key): bool => ($contains[$key] ?? null) === true;
        $id = $text($data['packageId'] ?? null);
        $createdAt = $text($data['createdAt'] ?? null);
        $version = $text($data['croonVersion'] ?? null);
        $installation = $text($origin['installationId'] ?? null);
        $php = $text($requirements['php'] ?? null);

        $uuid = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

        if ($type === null || $id === null || preg_match($uuid, $id) !== 1 || $createdAt === null || $version === null
            || $installation === null || preg_match($uuid, $installation) !== 1 || $php === null) {
            throw new PackageRefused('package_invalid');
        }

        // What it holds must be what its type holds; people and secrets only sealed, in a complete package.
        if ($flag('project') !== $type->hasProject() || $flag('content') !== $type->hasContent()
            || (($flag('users') || $flag('secrets')) && ($encryption === null || $type !== PackageType::Complete))) {
            throw new PackageRefused('package_invalid');
        }

        // A release travels only in a complete package, with both of its entries listed.
        $listed = array_flip(array_map(static fn(ArchivedFile $file): string => $file->path, $files));

        if ($release !== null && ($type !== PackageType::Complete || ! ReleaseManifest::isVersion($release)
            || ! isset($listed[PackageRelease::MANIFEST], $listed[PackageRelease::ARCHIVE]))) {
            throw new PackageRefused('package_invalid');
        }

        return new self(
            $id,
            $type,
            $createdAt,
            $version,
            ['installationId' => $installation, 'name' => is_string($origin['name'] ?? null) ? $origin['name'] : '', 'environment' => is_string($origin['environment'] ?? null) ? $origin['environment'] : ''],
            $text($data['schemaHash'] ?? null),
            ['php' => $php, 'extensions' => array_values(array_filter(is_array($requirements['extensions'] ?? null) ? $requirements['extensions'] : [], is_string(...)))],
            [
                'project' => $flag('project'),
                'content' => $flag('content'),
                'media' => $flag('media'),
                'personalData' => $flag('personalData'),
                'users' => $flag('users'),
                'secrets' => $flag('secrets'),
            ],
            $encryption,
            array_filter($counts, static fn(mixed $count, int|string $key): bool => is_string($key) && is_int($count), ARRAY_FILTER_USE_BOTH),
            self::models($section('models'), withRecords: true),
            array_map(static fn(array $model): array => ['id' => $model['id'], 'apiKey' => $model['apiKey']], self::models($section('excluded'), withRecords: false)),
            $files,
            is_string($check) && $check !== '' ? $check : null,
            $release,
        );
    }

    /**
     * Whether `$password` is the one the package was made with: it opens
     * the sealed package ID. False for a package made without one.
     */
    public function unlockedBy(#[SensitiveParameter] string $password): bool
    {
        if ($this->encryption === null || $this->passwordCheck === null || ! PasswordBox::available()) {
            return false;
        }

        $key = $this->encryption->key($password);

        try {
            return PasswordBox::open($this->passwordCheck, $key) === $this->packageId;
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * The parts an import can take from this package.
     *
     * @return list<PackagePart>
     */
    public function parts(): array
    {
        return PackagePart::containedIn($this->contains);
    }

    /**
     * Refuses a package this installation cannot read: from a newer major
     * or minor version of Croon (a patch changes nothing of a package), or
     * needing what this server lacks. Older ones are accepted.
     *
     * @throws PackageRefused `package_newer` (with the `version`), `requirements` (with the `php` version and the `extensions` missing)
     */
    public function assertReadable(): void
    {
        $minor = static fn(string $version): array => array_map(intval(...), array_slice(explode('.', $version . '.0'), 0, 2));

        if ($minor($this->croonVersion) > $minor(Application::VERSION)) {
            throw new PackageRefused('package_newer', ['version' => $this->croonVersion]);
        }

        $missing = array_values(array_filter($this->requirements['extensions'], static fn(string $extension): bool => ! extension_loaded($extension)));

        if (version_compare(PHP_VERSION, $this->requirements['php'], '<') || $missing !== []) {
            throw new PackageRefused('requirements', ['php' => $this->requirements['php'], 'extensions' => $missing]);
        }
    }

    public function file(string $path): ?ArchivedFile
    {
        return $this->byPath[$path] ?? null;
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'generator' => 'Croon',
            'packageId' => $this->packageId,
            'type' => $this->type->value,
            'createdAt' => $this->createdAt,
            'croonVersion' => $this->croonVersion,
            'origin' => $this->origin,
            'schemaHash' => $this->schemaHash,
            'requirements' => $this->requirements,
            'contains' => $this->contains,
            'encryption' => $this->encryption === null ? null : [
                ...$this->encryption->toArray(),
                ...($this->passwordCheck === null ? [] : ['check' => base64_encode($this->passwordCheck)]),
                'files' => array_map(
                    static fn(PackagePart $part): string => $part->privateFile(),
                    array_values(array_filter($this->parts(), static fn(PackagePart $part): bool => $part->isPrivate())),
                ),
            ],
            'release' => $this->release === null ? null : ['version' => $this->release, 'manifest' => PackageRelease::MANIFEST, 'archive' => PackageRelease::ARCHIVE],
            'counts' => (object) $this->counts,
            'models' => $this->models,
            'excluded' => $this->excluded,
            'files' => array_map(static fn(ArchivedFile $file): array => $file->toArray(), $this->files),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * @param  array<mixed>  $list
     * @return list<array{id: string, apiKey: string, records: int, fields: list<string>}>
     *
     * @throws PackageRefused
     */
    private static function models(array $list, bool $withRecords): array
    {
        $models = [];

        foreach ($list as $model) {
            if (! is_array($model) || ! is_string($model['id'] ?? null) || ! is_string($model['apiKey'] ?? null) || ($withRecords && ! is_int($model['records'] ?? null))) {
                throw new PackageRefused('package_invalid');
            }

            $fields = is_array($model['fields'] ?? null) ? array_values(array_filter($model['fields'], is_string(...))) : [];
            $models[] = ['id' => $model['id'], 'apiKey' => $model['apiKey'], 'records' => is_int($model['records'] ?? null) ? $model['records'] : 0, 'fields' => $fields];
        }

        return $models;
    }
}
