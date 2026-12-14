<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Update\ReleaseManifest;
use Croon\Update\ReleaseSignature;
use ZipArchive;

/**
 * A small release for tests: an archive of `$files` under `croon/`,
 * its manifest, and the manifest signed with a key pair made for the test.
 */
final readonly class FakeRelease
{
    /**
     * @param  non-empty-string  $publicKey
     * @param  non-empty-string  $secretKey
     */
    private function __construct(
        public string $archive,
        public ReleaseManifest $manifest,
        public string $envelope,
        public string $publicKey,
        public string $secretKey,
    ) {}

    /**
     * @param  array<string, string>  $files  contents by path
     * @param  non-empty-string|null  $secretKey  the signing key; a new one by default
     */
    public static function build(string $folder, string $version, array $files, ?string $secretKey = null, string $php = '8.3.0'): self
    {
        if (! is_dir($folder)) {
            mkdir($folder, 0777, true);
        }

        $secretKey ??= sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $archive = $folder . '/croon-' . $version . '.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addEmptyDir('croon');
        $listed = [];

        foreach ($files as $path => $contents) {
            $zip->addFromString(ReleaseManifest::ARCHIVE_ROOT . $path, $contents);
            $listed[$path] = [hash('sha256', $contents), strlen($contents)];
        }

        $zip->close();
        $manifest = new ReleaseManifest(
            version: $version,
            released: '2026-11-17',
            php: $php,
            extensions: ['dom'],
            archiveFile: basename($archive),
            archiveBytes: (int) filesize($archive),
            archiveSha256: (string) hash_file('sha256', $archive),
            notes: 'https://example.com/notes/' . $version,
            files: $listed,
        );
        $public = sodium_crypto_sign_publickey_from_secretkey($secretKey);

        return new self($archive, $manifest, ReleaseSignature::sign($manifest->toPayload(), $secretKey), $public, $secretKey);
    }

    /**
     * The feed that announces this release, with links next to it.
     */
    public function feed(): string
    {
        return json_encode(['product' => 'croon', 'latest' => [
            'version' => $this->manifest->version,
            'manifest' => 'croon-' . $this->manifest->version . '.json',
            'archive' => basename($this->archive),
        ]], JSON_THROW_ON_ERROR);
    }
}
