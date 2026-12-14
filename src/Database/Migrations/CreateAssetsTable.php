<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The media library: one row per asset, with what was detected from its
 * file (kind, media type, size, dimensions, EXIF orientation, SHA-256
 * hash), its stored file name and the uploaded one, its focal point, alt
 * text and title by language (JSON), and `revision`, which versions its
 * URLs. The hash index finds duplicate uploads.
 */
final readonly class CreateAssetsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000012_create_assets';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('assets') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                kind VARCHAR(10) NOT NULL,
                mime VARCHAR(100) NOT NULL,
                size BIGINT NOT NULL,
                name VARCHAR(255) NOT NULL,
                file VARCHAR(100) NOT NULL,
                width INTEGER NULL,
                height INTEGER NULL,
                orientation SMALLINT NOT NULL,
                hash CHAR(64) NOT NULL,
                focal_x DOUBLE PRECISION NULL,
                focal_y DOUBLE PRECISION NULL,
                alt {$document} NOT NULL,
                title {$document} NOT NULL,
                revision INTEGER NOT NULL,
                created_by VARCHAR(36) NOT NULL,
                updated_by VARCHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('assets_hash', 'assets', ['hash']);
        $connection->createIndex('assets_created', 'assets', ['created_at']);
        $connection->createIndex('assets_kind', 'assets', ['kind', 'created_at']);
    }
}
