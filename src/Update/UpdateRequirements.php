<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Install\Requirement;

/**
 * Whether this server can install a release and then run it: the PHP
 * version and extensions the release needs, the extensions updating needs
 * (`sodium` to verify signatures, `zip` to extract), write access to the
 * code's folders, and disk space for the archive, the staged files, and
 * the copies kept for a rollback. The identifiers are stable: the panel
 * translates them.
 */
final readonly class UpdateRequirements
{
    /**
     * @param  list<string>  $extensions  the extensions this server has, lowercase
     */
    public function __construct(
        private string $root,
        private UpdateStore $store,
        private string $phpVersion,
        private array $extensions,
    ) {}

    public static function forServer(string $root, UpdateStore $store): self
    {
        return new self($root, $store, PHP_VERSION, array_map(strtolower(...), get_loaded_extensions()));
    }

    /**
     * The checks for updating at all, before a release is known.
     *
     * @return list<Requirement>
     */
    public function forUpdating(): array
    {
        return [
            new Requirement('sodium', $this->has('sodium'), true),
            new Requirement('zip', $this->has('zip'), true),
            $this->writable(),
        ];
    }

    /**
     * Every check for installing `$release`.
     *
     * @return list<Requirement>
     */
    public function forRelease(ReleaseManifest $release): array
    {
        $missing = array_values(array_filter($release->extensions, fn(string $extension): bool => ! $this->has($extension)));
        $needed = $release->archiveBytes + 2 * $release->unpackedBytes();
        $free = $this->store->freeBytes();

        return [
            new Requirement('php', version_compare($this->phpVersion, $release->php, '>='), true, $this->phpVersion),
            new Requirement('extensions', $missing === [], true, implode(', ', $missing)),
            ...$this->forUpdating(),
            new Requirement('disk_space', $free === null || $free >= $needed, true, (string) $needed),
        ];
    }

    private function has(string $extension): bool
    {
        return in_array($extension, $this->extensions, true);
    }

    /**
     * Whether the folders an update writes to are writable; its value names
     * the first that is not.
     */
    private function writable(): Requirement
    {
        foreach (['', 'storage', ...CodeSwap::MANAGED] as $folder) {
            $path = rtrim($this->root . '/' . $folder, '/');

            if (file_exists($path) && ! is_writable($path)) {
                return new Requirement('writable', false, true, $folder === '' ? '/' : $folder . '/');
            }
        }

        return new Requirement('writable', true, true);
    }
}
