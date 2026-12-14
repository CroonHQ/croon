<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Config\DatabaseConfig;
use Croon\Config\DatabaseDriver;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Users\PasswordRules;
use Croon\Validation\ValidationFailed;
use SensitiveParameter;

/**
 * Validated installer input: the installation's settings, its first
 * administrator, and what it starts with: nothing; the example project
 * (`example`); or a package, with the file chosen in `storage/packages/`
 * and the password it was made with (`InstallPackages`), which also opens
 * the people and secrets it carries.
 */
final readonly class InstallRequest
{
    /** Longest indexed text column that fits utf8mb4 on every MySQL version. */
    public const int MAXIMUM_TEXT_LENGTH = 191;

    private function __construct(
        public Environment $environment,
        public SchemaEditing $schemaEditing,
        public DatabaseConfig $database,
        public string $adminName,
        public string $adminEmail,
        #[SensitiveParameter]
        public string $adminPassword,
        public ?string $package = null,
        #[SensitiveParameter]
        public ?string $packagePassword = null,
        public bool $example = false,
    ) {}

    /**
     * @param  array<mixed>  $input  decoded JSON body
     *
     * @throws ValidationFailed
     */
    public static function fromArray(array $input): self
    {
        $errors = [];
        $database = is_array($input['database'] ?? null) ? $input['database'] : [];
        $admin = is_array($input['admin'] ?? null) ? $input['admin'] : [];

        $environment = Environment::tryFrom(self::text($input, 'environment'));
        $schemaEditing = array_key_exists('schemaEditing', $input)
            ? SchemaEditing::tryFrom(self::text($input, 'schemaEditing'))
            : SchemaEditing::defaultFor($environment ?? Environment::Production);
        $driver = DatabaseDriver::tryFrom(self::text($database, 'driver'));
        $prefix = self::text($database, 'prefix') ?: DatabaseConfig::DEFAULT_PREFIX;
        $name = self::text($admin, 'name');
        $email = self::text($admin, 'email');
        $password = is_string($admin['password'] ?? null) ? $admin['password'] : '';
        $package = $input['package'] ?? null;
        $packagePassword = $input['packagePassword'] ?? null;
        $example = $input['example'] ?? false;

        // An installation starts with one thing: the example or a package.
        if (! is_bool($example) || ($example && $package !== null)) {
            $errors['example'] = 'invalid';
        }

        // A file name, never control characters such as NUL, which some file functions cut at.
        if ($package !== null && (! is_string($package) || $package === '' || strlen($package) > 255 || preg_match('/[\x00-\x1F\x7F]/', $package) === 1)) {
            $errors['package'] = 'invalid';
        }

        if ($packagePassword !== null && (! is_string($packagePassword) || strlen($packagePassword) > 1024)) {
            $errors['packagePassword'] = 'invalid';
        }

        if ($environment === null) {
            $errors['environment'] = 'invalid';
        }

        if ($schemaEditing === null) {
            $errors['schemaEditing'] = 'invalid';
        }

        if ($driver === null || ! $driver->isAvailable()) {
            $errors['database.driver'] = 'unavailable';
        }

        if (preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $prefix) !== 1) {
            $errors['database.prefix'] = 'invalid';
        }

        $port = filter_var($database['port'] ?? 3306, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);

        if ($driver === DatabaseDriver::Mysql) {
            // Host and name go into the PDO DSN, so they may not contain `;`.
            $patterns = ['host' => '/^[A-Za-z0-9.\-:\[\]]+$/', 'name' => '/^[A-Za-z0-9_$\-]{1,64}$/', 'user' => '/./'];

            foreach ($patterns as $field => $pattern) {
                $value = self::text($database, $field);

                if ($value === '') {
                    $errors['database.' . $field] = 'required';
                } elseif (preg_match($pattern, $value) !== 1) {
                    $errors['database.' . $field] = 'invalid';
                }
            }

            if (! is_int($port)) {
                $errors['database.port'] = 'invalid';
            }
        }

        if ($name === '') {
            $errors['admin.name'] = 'required';
        } elseif (mb_strlen($name) > self::MAXIMUM_TEXT_LENGTH) {
            $errors['admin.name'] = 'too_long';
        }

        if (mb_strlen($email) > self::MAXIMUM_TEXT_LENGTH) {
            $errors['admin.email'] = 'too_long';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['admin.email'] = 'invalid';
        }

        $passwordError = PasswordRules::violation($password);

        if ($passwordError !== null) {
            $errors['admin.password'] = $passwordError;
        }

        if ($errors !== [] || $environment === null || $driver === null || $schemaEditing === null) {
            throw new ValidationFailed($errors);
        }

        return new self(
            environment: $environment,
            schemaEditing: $schemaEditing,
            database: $driver === DatabaseDriver::Sqlite
                ? DatabaseConfig::sqlite(prefix: $prefix)
                : new DatabaseConfig(
                    driver: $driver,
                    prefix: $prefix,
                    host: self::text($database, 'host'),
                    port: is_int($port) ? $port : 3306,
                    name: self::text($database, 'name'),
                    user: self::text($database, 'user'),
                    password: is_string($database['password'] ?? null) ? $database['password'] : '',
                ),
            adminName: $name,
            adminEmail: $email,
            adminPassword: $password,
            package: is_string($package) ? $package : null,
            packagePassword: is_string($package) && is_string($packagePassword) && $packagePassword !== '' ? $packagePassword : null,
            example: $example === true,
        );
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function text(array $values, string $key): string
    {
        $value = $values[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
