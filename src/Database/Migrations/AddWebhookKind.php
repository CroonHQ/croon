<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * What each row of `webhooks` is (`kind`): a webhook, as every row stored
 * before deploys existed, or a deploy's build hook, which reuses the
 * webhooks' encrypted URL, delivery queue, and retries.
 */
final readonly class AddWebhookKind implements Migration
{
    public function id(): string
    {
        return '2026_11_17_000017_add_webhook_kind';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('webhooks', 'kind', "VARCHAR(10) NOT NULL DEFAULT 'webhook'");
    }
}
