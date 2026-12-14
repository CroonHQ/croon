<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * Databases Croon runs on, each through its PDO extension.
 */
enum DatabaseDriver: string
{
    case Sqlite = 'sqlite';
    case Mysql = 'mysql';

    public function pdoExtension(): string
    {
        return 'pdo_' . $this->value;
    }

    public function isAvailable(): bool
    {
        return extension_loaded($this->pdoExtension());
    }
}
