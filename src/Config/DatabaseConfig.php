<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * Connection settings. SQLite needs only a file path, relative to the
 * installation root; MySQL needs a server and credentials.
 */
final readonly class DatabaseConfig
{
    public const string DEFAULT_PREFIX = 'croon_';

    public const string DEFAULT_SQLITE_PATH = 'storage/database.sqlite';

    public function __construct(
        public DatabaseDriver $driver,
        public string $prefix = self::DEFAULT_PREFIX,
        public string $path = self::DEFAULT_SQLITE_PATH,
        public string $host = 'localhost',
        public int $port = 3306,
        public string $name = '',
        public string $user = '',
        public string $password = '',
    ) {}

    public static function sqlite(string $path = self::DEFAULT_SQLITE_PATH, string $prefix = self::DEFAULT_PREFIX): self
    {
        return new self(DatabaseDriver::Sqlite, $prefix, path: $path);
    }

    /**
     * @return array<string, string|int>
     */
    public function toArray(): array
    {
        return match ($this->driver) {
            DatabaseDriver::Sqlite => [
                'driver' => $this->driver->value,
                'path' => $this->path,
                'prefix' => $this->prefix,
            ],
            DatabaseDriver::Mysql => [
                'driver' => $this->driver->value,
                'host' => $this->host,
                'port' => $this->port,
                'name' => $this->name,
                'user' => $this->user,
                'password' => $this->password,
                'prefix' => $this->prefix,
            ],
        };
    }
}
