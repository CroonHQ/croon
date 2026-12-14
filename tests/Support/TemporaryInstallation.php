<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\DatabaseConfig;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Paths;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Throwaway installation folders for tests, removed after each test.
 */
final class TemporaryInstallation
{
    public const string SHELL = '<!doctype html><html><head><title>App</title></head><body></body></html>';

    /** @var list<string> */
    private static array $roots = [];

    /**
     * Creates an installation with a built panel and installer and an empty
     * storage folder; `$installed` also writes a config.php with
     * `$environment`, `$schemaEditing`, and `$database` (by default, an
     * SQLite file of its own).
     */
    public static function create(
        bool $installed = false,
        Environment $environment = Environment::Development,
        SchemaEditing $schemaEditing = SchemaEditing::Open,
        ?DatabaseConfig $database = null,
    ): Paths {
        $paths = new Paths(sys_get_temp_dir() . '/croon-test-' . bin2hex(random_bytes(8)));
        mkdir($paths->storage(), recursive: true);
        mkdir($paths->panel(''), recursive: true);
        file_put_contents($paths->panel('index.html'), self::SHELL);
        file_put_contents($paths->panel('install.html'), self::SHELL);
        self::$roots[] = $paths->root;

        if ($installed) {
            (new ConfigFile($paths->config()))->write(new Config(
                installationId: '019a8b7c-0000-7000-8000-000000000000',
                environment: $environment,
                schemaEditing: $schemaEditing,
                secret: str_repeat('a', 64),
                database: $database ?? DatabaseConfig::sqlite(),
            ));
        }

        return $paths;
    }

    /**
     * A copy of an installation as it is now (files, database, and
     * storage): another installation of the same project, such as
     * production next to development, signed in alike.
     */
    public static function copy(Paths $from): Paths
    {
        $paths = new Paths(sys_get_temp_dir() . '/croon-test-' . bin2hex(random_bytes(8)));
        self::$roots[] = $paths->root;
        self::copyFolder($from->root, $paths->root);

        return $paths;
    }

    /**
     * Replaces the schema folder of `$to` with that of `$from`, as a pull
     * or an upload brings the files of another installation.
     */
    public static function copySchema(Paths $from, Paths $to): void
    {
        self::remove($to->schema());
        self::copyFolder($from->schema(), $to->schema());
    }

    public static function cleanUp(): void
    {
        foreach (self::$roots as $root) {
            self::remove($root);
        }

        self::$roots = [];
    }

    private static function copyFolder(string $from, string $to): void
    {
        mkdir($to, recursive: true);
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($entries as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }

            $target = $to . substr($entry->getPathname(), strlen($from));
            $entry->isDir() ? mkdir($target) : copy($entry->getPathname(), $target);
        }
    }

    private static function remove(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($directory);
    }
}
