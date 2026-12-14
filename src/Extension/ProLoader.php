<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Paths;
use Croon\Update\ReleaseSignature;
use Croon\Update\UpdateFailed;
use JsonException;
use Throwable;

/**
 * Loads the Pro package on every request, only when it is the one signed:
 * its manifest (`pro/manifest.json`) must verify with a trusted release
 * key, name this Croon's contract version and a Croon version no newer
 * than this one, and list every file with the SHA-256 it has. Then Pro's
 * classes load from `pro/src/`, those the manifest lists only, and its
 * entry is the extension that registers. Otherwise Croon runs without it
 * and says why (`ProStatus`). Nothing skips the signature: a development
 * copy of Pro is signed with a development key that config.php trusts.
 *
 * Hashing every file on every request would cost too much on shared
 * hosting, so the files' sizes and change times of the last check are
 * kept in `storage/pro-verified.json`, and the files are hashed again only
 * when one of them or the manifest changed.
 */
final readonly class ProLoader
{
    public function __construct(
        private Paths $paths,
        private ReleaseSignature $signature,
        private string $croonVersion,
    ) {}

    public function load(): ProStatus
    {
        $file = $this->paths->pro('manifest.json');

        if (! is_file($file)) {
            return ProStatus::absent();
        }

        try {
            $envelope = filesize($file) <= ReleaseSignature::MAX_BYTES ? file_get_contents($file) : false;
            $manifest = $this->manifest($envelope === false ? throw new ProRefused('manifest_invalid') : $envelope);
            $this->checkFiles($manifest, $envelope);

            return ProStatus::loaded($manifest->version, $manifest->contract, $this->entry($manifest));
        } catch (ProRefused $refused) {
            return ProStatus::refused($refused);
        }
    }

    /**
     * Checks a copy of Pro in `$folder` as `load()` would before it takes
     * the place of `pro/` (the installer's staged copy): its manifest, and
     * every file it lists hashed.
     *
     * @throws ProRefused
     */
    public function check(string $folder): ProManifest
    {
        $file = $folder . '/manifest.json';
        $envelope = is_file($file) && filesize($file) <= ReleaseSignature::MAX_BYTES ? file_get_contents($file) : false;
        $manifest = $this->manifest($envelope === false ? throw new ProRefused('manifest_invalid') : $envelope);

        foreach ($manifest->files as $path => [$sha256, $size]) {
            if (! is_file($folder . '/' . $path)) {
                throw new ProRefused('file_missing', $manifest->version);
            }

            if (filesize($folder . '/' . $path) !== $size || hash_file('sha256', $folder . '/' . $path) !== $sha256) {
                throw new ProRefused('file_modified', $manifest->version);
            }
        }

        return $manifest;
    }

    /**
     * @throws ProRefused
     */
    private function manifest(string $envelope): ProManifest
    {
        try {
            $manifest = ProManifest::fromPayload($this->signature->payload($envelope));
        } catch (UpdateFailed $failed) {
            throw new ProRefused($failed->reason);
        }

        if ($manifest->contract !== Contract::of($this->croonVersion)) {
            throw new ProRefused('contract_mismatch', $manifest->version);
        }

        if (version_compare($this->croonVersion, $manifest->requires, '<')) {
            throw new ProRefused('croon_too_old', $manifest->version);
        }

        return $manifest;
    }

    /**
     * Every file the manifest lists must be there and be the one signed.
     *
     * @throws ProRefused `file_missing`, `file_modified`
     */
    private function checkFiles(ProManifest $manifest, string $envelope): void
    {
        $fingerprints = [];

        foreach (array_keys($manifest->files) as $path) {
            $file = $this->paths->pro($path);

            if (! is_file($file)) {
                throw new ProRefused('file_missing', $manifest->version);
            }

            // The inode's change time too, which no one can set back as they can a file's time.
            $fingerprints[$path] = filesize($file) . ':' . filemtime($file) . ':' . filectime($file);
        }

        $checked = ['manifest' => hash('sha256', $envelope), 'files' => $fingerprints];

        if ($this->lastCheck() === $checked) {
            return;
        }

        foreach ($manifest->files as $path => [$sha256, $size]) {
            if (filesize($this->paths->pro($path)) !== $size || hash_file('sha256', $this->paths->pro($path)) !== $sha256) {
                throw new ProRefused('file_modified', $manifest->version);
            }
        }

        // Without a writable storage the files are hashed again next time.
        if (is_writable($this->paths->storage())) {
            file_put_contents($this->paths->storage('pro-verified.json'), json_encode($checked, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }

    /**
     * The files and manifest the last check found as signed, or null.
     *
     * @return array<mixed>|null
     */
    private function lastCheck(): ?array
    {
        $file = $this->paths->storage('pro-verified.json');
        $saved = is_file($file) ? file_get_contents($file) : false;

        try {
            $data = is_string($saved) ? json_decode($saved, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Loads Pro's classes from the files the manifest lists, and its entry.
     *
     * @throws ProRefused `entry_invalid`
     */
    private function entry(ProManifest $manifest): Extension
    {
        $root = $this->paths->pro();

        spl_autoload_register(static function (string $class) use ($manifest, $root): void {
            $path = $manifest->classFile($class);

            if ($path !== null) {
                require_once $root . '/' . $path;
            }
        });

        // Pro's own code runs here first: whatever it throws refuses it, as the request goes on without it.
        try {
            $entry = class_exists($manifest->entry) ? new ($manifest->entry)() : null;
        } catch (Throwable) {
            $entry = null;
        }

        return $entry instanceof Extension ? $entry : throw new ProRefused('entry_invalid', $manifest->version);
    }
}
