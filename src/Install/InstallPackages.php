<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Backups\BackupFailed;
use Croon\Operations\OperationConflict;
use Croon\Packages\Package;
use Croon\Packages\PackageManifest;
use Croon\Packages\PackageReader;
use Croon\Packages\PackageRefused;
use Croon\Packages\PackageStore;
use Croon\Packages\PackageType;
use Croon\Packages\PasswordBox;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use SensitiveParameter;

/**
 * The complete packages a new installation can start from: ZIPs in
 * `storage/packages/`, the folder that keeps packages and is never served.
 * They arrive by FTP, beside the single-file installer or the rest of
 * Croon at the root, from where the installer moves them into the folder
 * (`collect()`), or straight into it. The installer never takes an upload
 * from the browser: before an administrator exists, anyone could send one.
 *
 * A package holds a site's whole content, so before an administrator
 * exists only the person who made it may see or install it: a complete
 * package always has a password, chosen when it was made, and the
 * installer lists what a package holds only for the password that opens
 * it (`unlocked()`) and installs only with it (`check()`). Wrong passwords
 * are throttled by address (`InstallPasswordThrottle`). A ZIP that cannot
 * start an installation says why (`refusal`), so a file uploaded by mistake
 * is explained rather than hidden, without telling what it holds.
 */
final readonly class InstallPackages
{
    private PackageStore $store;

    /**
     * @param  string  $directory  `storage/packages/`
     * @param  string  $root  the installation's folder, where packages may arrive too
     */
    public function __construct(private string $directory, private string $root)
    {
        $this->store = new PackageStore($directory);
    }

    /**
     * Moves the packages uploaded to the root into the packages folder, so
     * they are never served from there, with a suffix when the folder holds
     * one of the same name; a ZIP that is not a package stays.
     */
    public function collect(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $path) {
            $file = basename($path);

            if (self::zipName($file) === null || ! is_file($path) || ! self::isPackage($path)) {
                continue;
            }

            if (! is_dir($this->directory)) {
                @mkdir($this->directory, 0o755, true);
            }

            $target = is_file($this->directory . '/' . $file) ? substr($file, 0, -4) . '-' . bin2hex(random_bytes(4)) . '.zip' : $file;
            @rename($path, $this->directory . '/' . $target);
        }
    }

    /**
     * How many ZIPs the folder holds, whatever they are.
     */
    public function count(): int
    {
        return count($this->zips());
    }

    /**
     * Forgets the wrong passwords once the installation is done.
     */
    public function forgetAttempts(): void
    {
        $path = dirname($this->directory) . '/' . InstallPasswordThrottle::FILE;

        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Every ZIP in the folder with what it holds, for someone already
     * signed in to the installation being restored.
     *
     * @return list<array{file: string, bytes: int, package: array<string, mixed>|null, refusal: array{reason: string, details: object}|null}>
     */
    public function all(): array
    {
        return $this->listed(null);
    }

    /**
     * Every ZIP in the folder, with what it holds for the packages
     * `$password` opens; the others say only why they cannot be used:
     * locked by another password (`package_locked`), made without one
     * (`package_unprotected`), or not a complete package. Null when
     * the password opens none of the packages that have one.
     *
     * @return list<array{file: string, bytes: int, package: array<string, mixed>|null, refusal: array{reason: string, details: object}|null}>|null
     */
    public function unlocked(#[SensitiveParameter] string $password): ?array
    {
        $found = $this->listed($password);
        $locked = array_filter($found, static fn(array $item): bool => ($item['refusal']['reason'] ?? null) === 'package_locked');
        $opened = array_filter($found, static fn(array $item): bool => $item['package'] !== null);

        return $locked !== [] && $opened === [] ? null : $found;
    }

    /**
     * The manifest of package `$file`, refused unless `$password` is the
     * one it was made with and it is a complete package this server reads;
     * the password must also open its sealed people and secrets. Nothing
     * is written.
     *
     * @throws ValidationFailed `package` → `not_found`, `package_invalid`, `not_complete`, `package_unprotected`, `package_newer`, or `requirements`; `packagePassword` → `required`, `invalid`, or `encryption_unavailable`
     */
    public function check(string $file, #[SensitiveParameter] ?string $password): PackageManifest
    {
        $path = $this->path($file) ?? throw new ValidationFailed(['package' => 'not_found']);

        try {
            $reader = PackageReader::open($path);
        } catch (PackageRefused $exception) {
            throw new ValidationFailed(['package' => $exception->reason]);
        }

        try {
            $manifest = $reader->manifest;

            if ($manifest->type !== PackageType::Complete) {
                throw new ValidationFailed(['package' => 'not_complete']);
            }

            if ($manifest->passwordCheck === null) {
                throw new ValidationFailed(['package' => 'package_unprotected']);
            }

            if ($password === null || $password === '') {
                throw new ValidationFailed(['packagePassword' => 'required']);
            }

            if (! PasswordBox::available()) {
                throw new ValidationFailed(['packagePassword' => 'encryption_unavailable']);
            }

            if (! $manifest->unlockedBy($password)) {
                throw new ValidationFailed(['packagePassword' => 'invalid']);
            }

            $refusal = self::refusal($manifest);

            if ($refusal !== null) {
                throw new ValidationFailed(['package' => $refusal->reason]);
            }

            $reader->openSealed($manifest->parts(), $password);

            return $manifest;
        } catch (OperationConflict $exception) {
            throw new ValidationFailed(['packagePassword' => $exception->reason === 'package_password' ? 'invalid' : $exception->reason]);
        } catch (PackageRefused $exception) {
            throw new ValidationFailed(['package' => $exception->reason]);
        } finally {
            $reader->close();
        }
    }

    /**
     * Makes package `$file`, which `check()` accepted, one of the packages
     * kept here, as an upload in the panel does, and returns its name
     * there: a ZIP uploaded by FTP gets a name of its own and its summary
     * beside it.
     *
     * @throws OperationConflict `write_failed` when it cannot be moved into place
     */
    public function adopt(string $file, PackageManifest $manifest, DateTimeImmutable $now): string
    {
        if (PackageStore::isName($file) && $this->store->find($file) !== null) {
            return $file;
        }

        $path = $this->path($file) ?? throw new OperationConflict('write_failed');
        $package = Package::of(PackageStore::nameFor($now), $manifest, Package::UPLOADED, (int) filesize($path), $now);

        try {
            $this->store->publish($path, $package);
        } catch (BackupFailed $exception) {
            throw new OperationConflict($exception->reason);
        }

        return $package->file;
    }

    /**
     * The ZIPs of the folder, the latest made first, with what each holds
     * when `$password` opens it, or always for a null `$password`.
     *
     * @return list<array{file: string, bytes: int, package: array<string, mixed>|null, refusal: array{reason: string, details: object}|null}>
     */
    private function listed(#[SensitiveParameter] ?string $password): array
    {
        $found = array_map(fn(string $path): array => $this->describe(basename($path), $password), $this->zips());
        usort($found, static fn(array $a, array $b): int => [$b['package']['createdAt'] ?? '', $a['file']] <=> [$a['package']['createdAt'] ?? '', $b['file']]);

        return $found;
    }

    /**
     * Why a package cannot start an installation, or null when it can.
     */
    private static function refusal(PackageManifest $manifest): ?PackageRefused
    {
        if ($manifest->type !== PackageType::Complete) {
            return new PackageRefused('not_complete');
        }

        if ($manifest->passwordCheck === null) {
            return new PackageRefused('package_unprotected');
        }

        try {
            $manifest->assertReadable();
        } catch (PackageRefused $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * A ZIP of the folder with what it holds, unless `$password` is given
     * and does not open it.
     *
     * @return array{file: string, bytes: int, package: array<string, mixed>|null, refusal: array{reason: string, details: object}|null}
     */
    private function describe(string $file, #[SensitiveParameter] ?string $password): array
    {
        $path = $this->directory . '/' . $file;
        $bytes = (int) filesize($path);
        $refused = static fn(string $reason, array $details = []): array => ['file' => $file, 'bytes' => $bytes, 'package' => null, 'refusal' => ['reason' => $reason, 'details' => (object) $details]];

        try {
            $reader = PackageReader::open($path);
        } catch (PackageRefused $exception) {
            return $refused($exception->reason, $exception->details);
        }

        $manifest = $reader->manifest;
        $reader->close();

        if ($password !== null) {
            if ($manifest->type !== PackageType::Complete) {
                return $refused('not_complete');
            }

            if ($manifest->passwordCheck === null) {
                return $refused('package_unprotected');
            }

            if (! $manifest->unlockedBy($password)) {
                return $refused('package_locked');
            }
        }

        $refusal = self::refusal($manifest);

        return [
            'file' => $file,
            'bytes' => $bytes,
            'package' => [
                'packageId' => $manifest->packageId,
                'type' => $manifest->type->value,
                'createdAt' => $manifest->createdAt,
                'croonVersion' => $manifest->croonVersion,
                'origin' => $manifest->origin,
                'contains' => $manifest->contains,
                'counts' => (object) $manifest->counts,
                'sealed' => $manifest->contains['users'] || $manifest->contains['secrets'],
                'release' => $manifest->release,
                'requirements' => $manifest->requirements,
            ],
            'refusal' => $refusal === null ? null : ['reason' => $refusal->reason, 'details' => (object) $refusal->details],
        ];
    }

    /**
     * The ZIPs of the folder, whatever the case of their extension.
     *
     * @return list<string>
     */
    private function zips(): array
    {
        return array_values(array_filter(glob($this->directory . '/*') ?: [], fn(string $path): bool => $this->path(basename($path)) !== null));
    }

    /**
     * Whether the ZIP at `$path` is a Croon package of any type.
     */
    private static function isPackage(string $path): bool
    {
        try {
            PackageReader::open($path)->close();
        } catch (PackageRefused) {
            return false;
        }

        return true;
    }

    /**
     * `$file` when it names a ZIP a folder may hold, or null.
     */
    private static function zipName(string $file): ?string
    {
        return basename($file) === $file && preg_match('/[\x00-\x1F\x7F]/', $file) !== 1 && str_ends_with(strtolower($file), '.zip') && ! str_starts_with($file, '.') ? $file : null;
    }

    /**
     * The path of a ZIP of the folder named `$file`, or null when there is none.
     */
    private function path(string $file): ?string
    {
        $path = $this->directory . '/' . $file;

        return self::zipName($file) !== null && is_file($path) ? $path : null;
    }
}
