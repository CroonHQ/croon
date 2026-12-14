<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The packages this installation has imported (`package_imports`): one
 * row per import that finished, with the package's ID, type, and origin,
 * the parts taken, where, when, by whom, and what it did, so a package
 * imported before is recognised and never applied twice by mistake.
 */
final readonly class CreatePackageImportsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000027_create_package_imports';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('package_imports') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                package_id CHAR(36) NOT NULL,
                type VARCHAR(10) NOT NULL,
                origin_installation CHAR(36) NOT NULL,
                origin_name VARCHAR(191) NOT NULL,
                parts VARCHAR(100) NOT NULL,
                job_id CHAR(36) NULL,
                environment VARCHAR(20) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id CHAR(36) NOT NULL,
                actor_name VARCHAR(191) NOT NULL,
                outcome {$document} NOT NULL,
                imported_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('package_imports_package', 'package_imports', ['package_id']);
    }
}
