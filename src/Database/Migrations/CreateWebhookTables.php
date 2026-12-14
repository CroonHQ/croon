<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Webhooks and their deliveries. `webhooks` keeps each one's settings; its
 * URL (build hook URLs work as passwords), signing secret, and custom
 * header values only encrypted with the installation's secret, with the
 * URL's masked form and the header names readable, to list them. `webhook_deliveries`
 * is the queue and its history: a delivery is written in the transaction of
 * the change it reports, sent after the response, and retried later.
 */
final readonly class CreateWebhookTables implements Migration
{
    public function id(): string
    {
        return '2026_11_17_000014_create_webhooks';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('webhooks') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                url_encrypted TEXT NOT NULL,
                url_display VARCHAR(2000) NOT NULL,
                events VARCHAR(500) NOT NULL,
                models {$document} NOT NULL,
                payload VARCHAR(10) NOT NULL,
                secret_encrypted TEXT NULL,
                header_names VARCHAR(1000) NOT NULL,
                headers_encrypted TEXT NULL,
                allow_private_network SMALLINT NOT NULL,
                enabled SMALLINT NOT NULL,
                debounce_seconds SMALLINT NOT NULL,
                created_by CHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('webhook_deliveries') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                webhook_id CHAR(36) NOT NULL,
                events {$document} NOT NULL,
                test SMALLINT NOT NULL,
                redelivery_of CHAR(36) NULL,
                status VARCHAR(10) NOT NULL,
                attempts SMALLINT NOT NULL,
                due_at VARCHAR(19) NOT NULL,
                lease_until VARCHAR(19) NULL,
                status_code SMALLINT NULL,
                duration_ms INTEGER NULL,
                response_excerpt VARCHAR(1000) NULL,
                error VARCHAR(191) NULL,
                created_at VARCHAR(19) NOT NULL,
                last_attempt_at VARCHAR(19) NULL
            )" . $connection->tableOptions(),
        );

        $connection->createIndex('webhook_deliveries_due', 'webhook_deliveries', ['status', 'due_at']);
        $connection->createIndex('webhook_deliveries_webhook', 'webhook_deliveries', ['webhook_id', 'id']);
    }
}
