<?php

declare(strict_types=1);

namespace Croon\Config;

use RuntimeException;

/**
 * Reads and writes config.php, the installation settings file that people
 * edit by FTP. Writing is atomic, so a failed write never leaves a broken
 * file behind.
 */
final readonly class ConfigFile
{
    private const string HEADER = <<<'PHP'
        <?php

        /**
         * Croon installation settings.
         *
         * Edit this file by FTP; it is never changed from the panel or the API.
         * Keep `secret` private: it protects sessions and stored credentials.
         *
         * environment: development, staging, or production (where this
         * installation runs).
         * schema_editing: open (models, fields, and languages can change in the
         * panel) or locked (they cannot; lock it once the site is live).
         * Without it, the structure is open in development and locked
         * elsewhere.
         * https_redirect (optional): true sends plain HTTP requests to HTTPS.
         * Turn it on once the site opens over HTTPS.
         * updates (optional): `feed`, the release feed's URL, `keys`, public
         * keys to trust besides Croon's own, `licenses`, the license service's
         * URL, and `mode`: builtin (the panel installs updates; the default)
         * or deployment (your deployment copies the code, so the panel only
         * announces updates and never installs them).
         */


        PHP;

    /**
     * @param  string  $path  config.php; temporary files are written to `$scratch`
     *                        (a folder that is never served) and moved into place
     */
    public function __construct(private string $path, private ?string $scratch = null) {}

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function read(): Config
    {
        $values = require $this->path;

        if (! is_array($values)) {
            throw new InvalidConfig('config.php must return an array.');
        }

        $database = $values['database'] ?? null;

        if (! is_array($database)) {
            throw new InvalidConfig('config.php has no database settings.');
        }

        // Older installations call the environment `mode` and have no
        // `schema_editing`: their schema could change only in development.
        $environmentKey = array_key_exists('environment', $values) ? 'environment' : 'mode';
        $environment = Environment::tryFrom(self::string($values, $environmentKey, ''))
            ?? throw new InvalidConfig(sprintf('config.php needs an "environment": development, staging, or production (found "%s").', self::string($values, $environmentKey, '')));
        $schemaEditing = array_key_exists('schema_editing', $values)
            ? SchemaEditing::tryFrom(self::string($values, 'schema_editing'))
                ?? throw new InvalidConfig('config.php needs "schema_editing" to be open or locked.')
            : SchemaEditing::defaultFor($environment);
        $httpsRedirect = $values['https_redirect'] ?? false;

        return new Config(
            installationId: self::string($values, 'installation_id'),
            environment: $environment,
            schemaEditing: $schemaEditing,
            secret: self::string($values, 'secret'),
            database: self::database($database),
            updates: self::updates($values['updates'] ?? []),
            httpsRedirect: is_bool($httpsRedirect) ? $httpsRedirect : throw new InvalidConfig('config.php needs "https_redirect" to be true or false, without quotes.'),
        );
    }

    public function write(Config $config): void
    {
        $values = [
            'installation_id' => $config->installationId,
            'environment' => $config->environment->value,
            'schema_editing' => $config->schemaEditing->value,
            'secret' => $config->secret,
            'database' => $config->database->toArray(),
        ];

        if ($config->httpsRedirect) {
            $values['https_redirect'] = true;
        }

        $defaults = new UpdateConfig();

        if ($config->updates->feed !== $defaults->feed || $config->updates->keys !== [] || $config->updates->licenses !== $defaults->licenses || $config->updates->mode !== $defaults->mode) {
            $values['updates'] = ['feed' => $config->updates->feed, 'keys' => $config->updates->keys, 'licenses' => $config->updates->licenses, 'mode' => $config->updates->mode->value];
        }

        $contents = self::HEADER . 'return ' . self::export($values) . ";\n";

        $temporary = ($this->scratch ?? dirname($this->path)) . '/config.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! rename($temporary, $this->path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException(sprintf('Could not write %s.', $this->path));
        }

        if (function_exists('opcache_invalidate')) {
            // Warns on hosts that restrict OPcache's functions, where the change takes a few seconds to be read.
            @opcache_invalidate($this->path, true);
        }
    }

    public function delete(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function database(array $values): DatabaseConfig
    {
        $driver = DatabaseDriver::tryFrom(self::string($values, 'driver'))
            ?? throw new InvalidConfig('config.php has an unknown database driver.');
        // Required: the default prefix has changed over time, so assuming it
        // could point an installation at another set of tables.
        $prefix = self::string($values, 'prefix');

        return match ($driver) {
            DatabaseDriver::Sqlite => DatabaseConfig::sqlite(
                self::string($values, 'path', DatabaseConfig::DEFAULT_SQLITE_PATH),
                $prefix,
            ),
            DatabaseDriver::Mysql => new DatabaseConfig(
                driver: $driver,
                prefix: $prefix,
                host: self::string($values, 'host', 'localhost'),
                port: self::port($values['port'] ?? 3306),
                name: self::string($values, 'name'),
                user: self::string($values, 'user'),
                password: self::string($values, 'password', ''),
            ),
        };
    }

    /**
     * The optional `updates` settings: a release feed's URL (http or https),
     * extra trusted public keys, and a license service's URL (http or https).
     */
    private static function updates(mixed $values): UpdateConfig
    {
        if (! is_array($values)) {
            throw new InvalidConfig('config.php needs "updates" to be an array.');
        }

        $defaults = new UpdateConfig();
        $feed = $values['feed'] ?? $defaults->feed;
        $keys = $values['keys'] ?? [];
        $licenses = $values['licenses'] ?? $defaults->licenses;
        $mode = $values['mode'] ?? UpdateMode::Builtin->value;
        $mode = (is_string($mode) ? UpdateMode::tryFrom($mode) : null)
            ?? throw new InvalidConfig('config.php needs "updates.mode" to be builtin or deployment.');

        if (! is_string($feed) || preg_match('#^https?://\S+$#iD', $feed) !== 1) {
            throw new InvalidConfig('config.php needs "updates.feed" to be an http or https URL.');
        }

        if (! is_string($licenses) || preg_match('#^https?://\S+$#iD', $licenses) !== 1) {
            throw new InvalidConfig('config.php needs "updates.licenses" to be an http or https URL.');
        }

        if (! is_array($keys) || ! array_is_list($keys) || array_filter($keys, static fn(mixed $key): bool => ! is_string($key)) !== []) {
            throw new InvalidConfig('config.php needs "updates.keys" to be a list of base64 public keys.');
        }

        /** @var list<string> $keys */
        return new UpdateConfig($feed, $keys, rtrim($licenses, '/'), $mode);
    }

    private static function port(mixed $value): int
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        return is_int($port) ? $port : throw new InvalidConfig('config.php has no valid database "port".');
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function string(array $values, string $key, ?string $default = null): string
    {
        $value = $values[$key] ?? $default;

        if (! is_string($value)) {
            throw new InvalidConfig(sprintf('config.php has no valid "%s".', $key));
        }

        return $value;
    }

    /**
     * Exports a value as PHP source with short array syntax.
     */
    private static function export(mixed $value, int $depth = 0): string
    {
        if (! is_array($value)) {
            return var_export($value, true);
        }

        $indent = str_repeat('    ', $depth + 1);
        $lines = [];

        foreach ($value as $key => $item) {
            $lines[] = $indent . var_export($key, true) . ' => ' . self::export($item, $depth + 1) . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
    }
}
