<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Content records as JSON documents, a draft and a published version each,
 * and the value index that filtering and sorting read.
 */
final readonly class CreateContentTables implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000005_create_content_tables';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();
        $binary = $connection->binaryCollation();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('records') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                model_id VARCHAR(20) NOT NULL,
                draft {$document} NOT NULL,
                published {$document} NULL,
                created_by VARCHAR(36) NOT NULL,
                updated_by VARCHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL,
                published_at VARCHAR(19) NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('records_model', 'records', ['model_id', 'updated_at']);

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('record_values') . " (
                record_id CHAR(36) NOT NULL,
                version VARCHAR(10) NOT NULL,
                field_id VARCHAR(20) NOT NULL,
                locale VARCHAR(20) NOT NULL,
                position INTEGER NOT NULL,
                text_value VARCHAR(191){$binary} NULL,
                number_value DOUBLE PRECISION NULL,
                PRIMARY KEY (record_id, version, field_id, locale, position)
            )" . $connection->tableOptions(),
        );

        foreach (['text_value', 'number_value'] as $column) {
            $connection->createIndex("record_values_{$column}", 'record_values', ['field_id', 'version', 'locale', $column]);
        }
    }
}
