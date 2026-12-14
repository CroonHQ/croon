<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * Settings of one installation, read from config.php.
 */
final readonly class Config
{
    public function __construct(
        public string $installationId,
        public Environment $environment,
        public SchemaEditing $schemaEditing,
        public string $secret,
        public DatabaseConfig $database,
        public UpdateConfig $updates = new UpdateConfig(),
        public bool $httpsRedirect = false,
    ) {}
}
