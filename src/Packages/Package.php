<?php

declare(strict_types=1);

namespace Croon\Packages;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A package in `storage/packages/`, exported here or uploaded to be
 * imported (`source`): its file name, its identity and type, when it was
 * made and where (`origin`), the Croon that made it, when it was added
 * here (`addedAt`, to the microsecond, which orders the list), its size,
 * what it holds, how many of each thing, and the version of the Croon
 * release it carries to install a new server from (`release`, or null).
 * Kept beside the archive as `{file}.json`, so listing packages never
 * opens them.
 */
final readonly class Package
{
    public const string EXPORTED = 'export';

    public const string UPLOADED = 'upload';

    /**
     * @param  array{installationId: string, name: string, environment: string}  $origin
     * @param  array<string, bool>  $contains
     * @param  array<string, int>  $counts
     */
    public function __construct(
        public string $file,
        public string $packageId,
        public string $type,
        public string $source,
        public string $createdAt,
        public string $croonVersion,
        public array $origin,
        public string $addedAt,
        public int $bytes,
        public array $contains,
        public array $counts,
        public ?string $release = null,
    ) {}

    public static function of(string $file, PackageManifest $manifest, string $source, int $bytes, DateTimeImmutable $addedAt): self
    {
        $added = $addedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

        return new self($file, $manifest->packageId, $manifest->type->value, $source, $manifest->createdAt, $manifest->croonVersion, $manifest->origin, $added, $bytes, $manifest->contains, $manifest->counts, $manifest->release);
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $origin = is_array($data['origin'] ?? null) ? $data['origin'] : [];
        $text = static fn(string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;
        [$file, $id, $type, $source, $createdAt, $version, $added] = [$text('file'), $text('packageId'), $text('type'), $text('source'), $text('createdAt'), $text('croonVersion'), $text('addedAt')];

        if ($file === null || $id === null || $type === null || $source === null || $createdAt === null || $version === null || $added === null || ! is_int($data['bytes'] ?? null)) {
            return null;
        }

        return new self(
            $file,
            $id,
            $type,
            $source,
            $createdAt,
            $version,
            [
                'installationId' => is_string($origin['installationId'] ?? null) ? $origin['installationId'] : '',
                'name' => is_string($origin['name'] ?? null) ? $origin['name'] : '',
                'environment' => is_string($origin['environment'] ?? null) ? $origin['environment'] : '',
            ],
            $added,
            $data['bytes'],
            array_filter(is_array($data['contains'] ?? null) ? $data['contains'] : [], static fn(mixed $flag, int|string $key): bool => is_string($key) && is_bool($flag), ARRAY_FILTER_USE_BOTH),
            array_filter(is_array($data['counts'] ?? null) ? $data['counts'] : [], static fn(mixed $count, int|string $key): bool => is_string($key) && is_int($count), ARRAY_FILTER_USE_BOTH),
            $text('release'),
        );
    }

    /**
     * Its type; one this version does not know reads as complete, the
     * most guarded.
     */
    public function packageType(): PackageType
    {
        return PackageType::tryFrom($this->type) ?? PackageType::Complete;
    }

    /**
     * @return array{file: string, packageId: string, type: string, source: string, createdAt: string, croonVersion: string, origin: array{installationId: string, name: string, environment: string}, addedAt: string, bytes: int, contains: object, counts: object, release: string|null}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'packageId' => $this->packageId,
            'type' => $this->type,
            'source' => $this->source,
            'createdAt' => $this->createdAt,
            'croonVersion' => $this->croonVersion,
            'origin' => $this->origin,
            'addedAt' => $this->addedAt,
            'bytes' => $this->bytes,
            'contains' => (object) $this->contains,
            'counts' => (object) $this->counts,
            'release' => $this->release,
        ];
    }
}
