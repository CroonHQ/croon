<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Update\ReleaseManifest;
use JsonException;

/**
 * What the signed `pro/manifest.json` says of the Pro package: its
 * version, the contract version it was built for, the Croon version it
 * needs at least, its entry class (an `Extension` under `Croon\Pro\`), and
 * every file it ships with its SHA-256 and size, by path inside `pro/`.
 */
final readonly class ProManifest
{
    public const string PRODUCT = 'croon-pro';

    /** The namespace of Pro's classes, loaded from `pro/src/`. */
    public const string CLASS_PREFIX = 'Croon\\Pro\\';

    /**
     * @param  array<string, array{string, int}>  $files  SHA-256 and size of each file, by path inside `pro/`
     */
    public function __construct(
        public string $version,
        public int $contract,
        public string $requires,
        public string $entry,
        public array $files,
    ) {}

    /**
     * Reads the payload a release key signed.
     *
     * @throws ProRefused `manifest_invalid`
     */
    public static function fromPayload(string $payload): self
    {
        try {
            $data = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProRefused('manifest_invalid');
        }

        if (! is_array($data) || ($data['product'] ?? null) !== self::PRODUCT) {
            throw new ProRefused('manifest_invalid');
        }

        $version = $data['version'] ?? null;
        $contract = $data['contract'] ?? null;
        $requires = $data['requires'] ?? null;
        $entry = $data['entry'] ?? null;
        $files = ReleaseManifest::files($data['files'] ?? null);

        if (
            ! is_string($version) || ! ReleaseManifest::isVersion($version)
            || ! is_int($contract) || $contract < 0
            || ! is_string($requires) || ! ReleaseManifest::isVersion($requires)
            || ! is_string($entry) || preg_match('/^Croon\\\\Pro\\\\[A-Z][A-Za-z0-9]*(\\\\[A-Z][A-Za-z0-9]*)*$/D', $entry) !== 1
            || $files === null
        ) {
            throw new ProRefused('manifest_invalid', is_string($version) && ReleaseManifest::isVersion($version) ? $version : null);
        }

        return new self($version, $contract, $requires, $entry, $files);
    }

    /**
     * The path inside `pro/` of a class of Pro (`src/` and its namespace),
     * or null for a class that is not Pro's or a file it does not ship.
     */
    public function classFile(string $class): ?string
    {
        if (! str_starts_with($class, self::CLASS_PREFIX)) {
            return null;
        }

        $path = 'src/' . str_replace('\\', '/', substr($class, strlen(self::CLASS_PREFIX))) . '.php';

        return isset($this->files[$path]) ? $path : null;
    }
}
