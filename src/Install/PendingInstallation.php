<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Paths;

/**
 * The settings of an installation that is restoring a package and is not
 * installed yet: what config.php will hold, kept meanwhile in
 * `storage/install-config.php`, never served (and, as a PHP file that only
 * returns an array, printing nothing if a server ever ran it). Its
 * existence is what tells that a restore is under way; `complete()` writes
 * config.php, which marks the installation as done, and removes it.
 */
final readonly class PendingInstallation
{
    public const string FILE = 'install-config.php';

    private ConfigFile $file;

    public function __construct(private Paths $paths)
    {
        $this->file = new ConfigFile($paths->storage(self::FILE), $paths->storage());
    }

    public function exists(): bool
    {
        return $this->file->exists();
    }

    public function read(): Config
    {
        return $this->file->read();
    }

    public function write(Config $config): void
    {
        $this->file->write($config);
    }

    public function delete(): void
    {
        $this->file->delete();
    }

    /**
     * Writes config.php with the pending settings, which ends the
     * installation, then forgets them.
     */
    public function complete(): Config
    {
        $config = $this->file->read();
        (new ConfigFile($this->paths->config(), $this->paths->storage()))->write($config);
        $this->file->delete();

        return $config;
    }
}
