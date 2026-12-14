<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Extension\Contract;
use JsonException;

/**
 * What a signed manifest says about one release: its version, the
 * extension contract it offers (its major version; see
 * `Croon\Extension\Contract`), what the server needs to run it, the
 * archive's size and SHA-256, a link to its release notes, and every file
 * it ships with its SHA-256 and size. The file list is what the updater checks the extracted archive against and
 * how it knows which files of the installed version no longer exist.
 *
 * Paths are relative to the installation's root (the archive keeps them
 * under one `croon/` folder), use `/`, and never climb out of it.
 *
 * A Croon Pro release has a manifest of the same form (`product`
 * `croon-pro`), whose paths are relative to the `pro/` folder, which its
 * archive keeps them under.
 */
final readonly class ReleaseManifest
{
    public const string PRODUCT = 'croon';

    public const string PRO_PRODUCT = 'croon-pro';

    /** The folder every file of a Croon release archive sits in. */
    public const string ARCHIVE_ROOT = 'croon/';

    /** The folder every file of a release archive sits in, by product. */
    private const array ARCHIVE_ROOTS = [self::PRODUCT => self::ARCHIVE_ROOT, self::PRO_PRODUCT => 'pro/'];

    private const string VERSION_PATTERN = '/^(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})(-[0-9A-Za-z.-]{1,40})?$/D';

    private const string PATH_PATTERN = '#^(?!.*(?:^|/)\.\.?(?:/|$))[A-Za-z0-9._@+-]+(?:/[A-Za-z0-9._@+-]+)*$#D';

    private const string SHA256_PATTERN = '/^[0-9a-f]{64}$/D';

    /** The extension contract the release offers. */
    public int $contract;

    /**
     * @param  list<string>  $extensions  PHP extensions the release requires
     * @param  array<string, array{string, int}>  $files  SHA-256 and size of each file, by path
     * @param  int|null  $contract  the contract it offers; its major version by default, as manifests made before contracts existed say nothing
     */
    public function __construct(
        public string $version,
        public string $released,
        public string $php,
        public array $extensions,
        public string $archiveFile,
        public int $archiveBytes,
        public string $archiveSha256,
        public ?string $notes,
        public array $files,
        ?int $contract = null,
        public string $product = self::PRODUCT,
    ) {
        $this->contract = $contract ?? Contract::of($version);
    }

    /**
     * Reads the payload a release key signed for `$product`.
     *
     * @throws UpdateFailed `manifest_invalid`
     */
    public static function fromPayload(string $payload, string $product = self::PRODUCT): self
    {
        try {
            $data = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdateFailed('manifest_invalid', 'The manifest is not JSON.', $exception);
        }

        $invalid = static fn(string $what): UpdateFailed => new UpdateFailed('manifest_invalid', sprintf('The manifest has no valid %s.', $what));

        if (! is_array($data) || ($data['product'] ?? null) !== $product || ! array_key_exists($product, self::ARCHIVE_ROOTS)) {
            throw $invalid('product');
        }

        $archive = is_array($data['archive'] ?? null) ? $data['archive'] : [];
        $version = self::string($data, 'version');
        $php = self::string($data, 'php');
        $notes = $data['notes'] ?? null;
        $contract = $data['contract'] ?? null;

        if (! self::isVersion($version)) {
            throw $invalid('version');
        }

        if ($contract !== null && (! is_int($contract) || $contract < 0)) {
            throw $invalid('contract');
        }

        if (preg_match('/^[0-9]+\.[0-9]+(\.[0-9]+)?$/D', $php) !== 1) {
            throw $invalid('PHP version');
        }

        if ($notes !== null && (! is_string($notes) || preg_match('#^https?://\S+$#D', $notes) !== 1)) {
            throw $invalid('notes link');
        }

        $file = self::string($archive, 'file');
        $sha256 = self::string($archive, 'sha256');
        $bytes = $archive['bytes'] ?? null;

        if (preg_match('/^[A-Za-z0-9._-]{1,100}\.zip$/D', $file) !== 1 || preg_match(self::SHA256_PATTERN, $sha256) !== 1 || ! is_int($bytes) || $bytes < 1) {
            throw $invalid('archive');
        }

        return new self(
            version: $version,
            released: self::string($data, 'released'),
            php: $php,
            extensions: self::extensions($data['extensions'] ?? null) ?? throw $invalid('extensions'),
            archiveFile: $file,
            archiveBytes: $bytes,
            archiveSha256: $sha256,
            notes: $notes,
            files: self::files($data['files'] ?? null) ?? throw $invalid('file list'),
            contract: $contract,
            product: $product,
        );
    }

    /**
     * The folder every file of the release's archive sits in.
     */
    public function archiveRoot(): string
    {
        return self::ARCHIVE_ROOTS[$this->product] ?? self::ARCHIVE_ROOTS[self::PRODUCT];
    }

    public static function isVersion(string $version): bool
    {
        return preg_match(self::VERSION_PATTERN, $version) === 1;
    }

    /**
     * Whether `$path` is safe to write under an installation's root:
     * relative, with `/` between plain names, never `.` or `..`.
     */
    public static function isSafePath(string $path): bool
    {
        return strlen($path) <= 400 && preg_match(self::PATH_PATTERN, $path) === 1;
    }

    /**
     * The payload to sign, in the form `fromPayload()` reads.
     */
    public function toPayload(): string
    {
        return json_encode([
            'product' => $this->product,
            'version' => $this->version,
            'contract' => $this->contract,
            'released' => $this->released,
            'php' => $this->php,
            'extensions' => $this->extensions,
            'archive' => ['file' => $this->archiveFile, 'bytes' => $this->archiveBytes, 'sha256' => $this->archiveSha256],
            'notes' => $this->notes,
            'files' => $this->files,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Whether this release is newer than `$installed`.
     */
    public function isNewerThan(string $installed): bool
    {
        return version_compare($this->version, $installed, '>');
    }

    /**
     * The bytes of every file once extracted.
     */
    public function unpackedBytes(): int
    {
        return array_sum(array_column($this->files, 1));
    }

    /**
     * What the panel shows of the release, without its file list.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'version' => $this->version,
            'released' => $this->released,
            'php' => $this->php,
            'extensions' => $this->extensions,
            'notes' => $this->notes,
            'archiveBytes' => $this->archiveBytes,
            'unpackedBytes' => $this->unpackedBytes(),
            'files' => count($this->files),
        ];
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= 200
            ? $value
            : throw new UpdateFailed('manifest_invalid', sprintf('The manifest has no valid %s.', $key));
    }

    /**
     * @return list<string>|null
     */
    private static function extensions(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        foreach ($value as $extension) {
            if (! is_string($extension) || preg_match('/^[a-z][a-z0-9_]{0,30}$/D', $extension) !== 1) {
                return null;
            }
        }

        return $value;
    }

    /**
     * A manifest's file list, SHA-256 and size by safe path, or null when
     * it is not one (a release's, or Pro's).
     *
     * @return array<string, array{string, int}>|null
     */
    public static function files(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        $files = [];

        foreach ($value as $path => $file) {
            if (
                ! is_string($path) || ! self::isSafePath($path) || ! is_array($file) || count($file) !== 2
                || ! is_string($file[0] ?? null) || preg_match(self::SHA256_PATTERN, $file[0]) !== 1
                || ! is_int($file[1] ?? null) || $file[1] < 0
            ) {
                return null;
            }

            $files[$path] = [$file[0], $file[1]];
        }

        return $files;
    }
}
