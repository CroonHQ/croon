<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Application;
use Croon\Extension\Contract;
use Croon\Update\ReleaseManifest;
use Croon\Update\ReleaseSignature;
use ZipArchive;

/**
 * A small Croon Pro release for tests, as the license service offers it:
 * an archive of a `pro/` folder (an entry class, a panel file, and its own
 * signed `manifest.json`), the release manifest, and both signed with
 * `$secretKey`, which the installation must trust. `$manifest` replaces or
 * adds to the payload of the `pro/manifest.json` inside.
 */
final readonly class FakeProRelease
{
    private function __construct(
        public string $archive,
        public ReleaseManifest $manifest,
        public string $envelope,
        public string $entry,
    ) {}

    /**
     * @param  non-empty-string  $secretKey
     * @param  array<string, mixed>  $manifest
     */
    public static function build(string $folder, string $version, string $secretKey, array $manifest = [], ?int $contract = null): self
    {
        if (! is_dir($folder)) {
            mkdir($folder, 0777, true);
        }

        $class = 'Pro' . bin2hex(random_bytes(6));
        $entry = "Croon\\Pro\\{$class}";
        $files = [
            "src/{$class}.php" => <<<PHP
                <?php

                declare(strict_types=1);

                namespace Croon\\Pro;

                final class {$class} implements \\Croon\\Extension\\Extension
                {
                    public function register(\\Croon\\Extension\\Registry \$registry): void
                    {
                    }
                }
                PHP,
            'panel/main.js' => "export function register() {}\n",
        ];
        $listed = [];

        foreach ($files as $path => $contents) {
            $listed[$path] = [hash('sha256', $contents), strlen($contents)];
        }

        $files['manifest.json'] = ReleaseSignature::sign(json_encode($manifest + [
            'product' => ReleaseManifest::PRO_PRODUCT,
            'version' => $version,
            'contract' => $contract ?? Contract::version(),
            'requires' => Application::VERSION,
            'entry' => $entry,
            'files' => $listed,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $secretKey);
        $archive = $folder . '/croon-pro-' . $version . '.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addEmptyDir('pro');
        $released = [];

        foreach ($files as $path => $contents) {
            $zip->addFromString('pro/' . $path, $contents);
            $released[$path] = [hash('sha256', $contents), strlen($contents)];
        }

        $zip->close();
        $release = new ReleaseManifest(
            version: $version,
            released: '2026-11-27',
            php: '8.3',
            extensions: [],
            archiveFile: basename($archive),
            archiveBytes: (int) filesize($archive),
            archiveSha256: (string) hash_file('sha256', $archive),
            notes: null,
            files: $released,
            contract: $contract ?? Contract::version(),
            product: ReleaseManifest::PRO_PRODUCT,
        );

        return new self($archive, $release, ReleaseSignature::sign($release->toPayload(), $secretKey), $entry);
    }

    /**
     * The license service's answer that offers this release, its links
     * relative to the service's root.
     */
    public function offer(): string
    {
        return json_encode(['release' => [
            'version' => $this->manifest->version,
            'manifest' => 'files/croon-pro-' . $this->manifest->version . '.json',
            'archive' => 'files/' . basename($this->archive),
        ]], JSON_THROW_ON_ERROR);
    }
}
