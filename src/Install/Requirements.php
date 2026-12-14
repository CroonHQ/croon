<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Config\DatabaseDriver;
use Croon\Paths;

/**
 * Checks that the server can run Croon. The identifiers are stable: the
 * installer translates them into explanations.
 */
final readonly class Requirements
{
    public const string MINIMUM_PHP = '8.3.0';

    /**
     * Extensions Croon cannot run without, besides a database driver;
     * a release's manifest repeats them, so the updater checks them first.
     *
     * @var list<string>
     */
    public const array REQUIRED_EXTENSIONS = ['dom'];

    public function __construct(private Paths $paths) {}

    /**
     * @return list<Requirement>
     */
    public function check(): array
    {
        $drivers = array_filter(DatabaseDriver::cases(), static fn(DatabaseDriver $driver): bool => $driver->isAvailable());

        return [
            new Requirement('php', version_compare(PHP_VERSION, self::MINIMUM_PHP, '>='), true, PHP_VERSION),
            new Requirement(
                'database_driver',
                $drivers !== [],
                true,
                implode(', ', array_map(static fn(DatabaseDriver $driver): string => $driver->value, $drivers)),
            ),
            new Requirement('storage_writable', is_writable($this->paths->storage()), true),
            new Requirement('config_writable', $this->canWriteConfig(), true),
            new Requirement('media_writable', $this->canWriteMedia(), false),
            ...array_map(static fn(string $extension): Requirement => new Requirement($extension, extension_loaded($extension), true), self::REQUIRED_EXTENSIONS),
            new Requirement('images', extension_loaded('imagick') || extension_loaded('gd'), false, extension_loaded('imagick') ? 'imagick' : (extension_loaded('gd') ? 'gd' : '')),
            new Requirement('sodium', extension_loaded('sodium'), false),
            new Requirement('zip', extension_loaded('zip'), false),
        ];
    }

    /**
     * @param  list<Requirement>  $requirements
     */
    public static function allRequiredPassed(array $requirements): bool
    {
        foreach ($requirements as $requirement) {
            if ($requirement->required && ! $requirement->passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether uploads can be stored in the public `media/` folder: without
     * it, the media library cannot take files.
     */
    public function canWriteMedia(): bool
    {
        $media = $this->paths->media();

        return is_dir($media) ? is_writable($media) : is_writable($this->paths->root);
    }

    private function canWriteConfig(): bool
    {
        $config = $this->paths->config();

        return is_file($config) ? is_writable($config) : is_writable(dirname($config));
    }
}
