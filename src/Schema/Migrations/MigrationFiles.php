<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\CanonicalJson;
use Croon\Validation\ValidationFailed;
use JsonException;
use RuntimeException;

/**
 * Reads and writes `schema/migrations/`: one canonical JSON file per
 * migration, named so the files sort in the order they were made, which
 * is the order they run in. They travel with the schema files (a pull, an
 * upload, a backup), and the schema folder's `.htaccess` keeps them from
 * being served.
 */
final readonly class MigrationFiles
{
    public const string FOLDER = 'migrations';

    /**
     * @param  string  $folder  the schema folder
     */
    public function __construct(private string $folder) {}

    /**
     * Every migration in file order, and the errors of the files that do
     * not read, by `migrations/{file}: {path}`.
     *
     * @return array{migrations: list<SchemaMigration>, errors: array<string, string>}
     */
    public function read(): array
    {
        $texts = [];

        foreach (glob($this->folder . '/' . self::FOLDER . '/*.json') ?: [] as $path) {
            $texts[self::FOLDER . '/' . basename($path)] = (string) file_get_contents($path);
        }

        return self::parse($texts);
    }

    /**
     * Reads migrations from file texts by path under `schema/`, by the
     * same rules, as a package carries them.
     *
     * @param  array<string, string>  $texts
     * @return array{migrations: list<SchemaMigration>, errors: array<string, string>}
     */
    public static function parse(array $texts): array
    {
        ksort($texts, SORT_STRING);
        $migrations = [];
        $errors = [];
        $ids = [];

        foreach ($texts as $file => $text) {
            try {
                $migration = SchemaMigration::read(json_decode($text, true, 128, JSON_THROW_ON_ERROR), $file);
            } catch (JsonException) {
                $errors[$file] = 'invalid_json';

                continue;
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors["{$file}: {$key}"] = $code;
                }

                continue;
            }

            if (isset($ids[$migration->id])) {
                $errors["{$file}: id"] = 'taken';

                continue;
            }

            $ids[$migration->id] = true;
            $migrations[] = $migration;
        }

        return ['migrations' => $migrations, 'errors' => $errors];
    }

    /**
     * Writes a migration, unless a file of its ID is already there: a
     * completion that runs again after a failure finds the one it wrote.
     * Returns whether it wrote it.
     */
    public function write(SchemaMigration $migration): bool
    {
        $folder = $this->folder . '/' . self::FOLDER;

        if ((glob($folder . '/' . $migration->id . '*.json') ?: []) !== []) {
            return false;
        }

        if (! is_dir($folder) && ! mkdir($folder, 0o775, true) && ! is_dir($folder)) {
            throw new RuntimeException(sprintf('Cannot create %s.', $folder));
        }

        $path = $this->folder . '/' . $migration->file;
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, CanonicalJson::encode($migration, pretty: true) . "\n", LOCK_EX) === false || ! rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }

        return true;
    }

    /**
     * Removes a migration's file, as when the change it goes with could not
     * be written.
     */
    public function remove(SchemaMigration $migration): void
    {
        $path = $this->folder . '/' . $migration->file;

        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException(sprintf('Could not delete %s.', $path));
        }
    }
}
