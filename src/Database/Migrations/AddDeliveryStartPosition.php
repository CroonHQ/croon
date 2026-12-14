<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Where the change log stood when a delivery's latest attempt started
 * (`start_position`), so a deploy counts as pending exactly the changes
 * made after its last received run began, whatever second they fell in.
 * Deliveries attempted before it existed keep NULL.
 */
final readonly class AddDeliveryStartPosition implements Migration
{
    public function id(): string
    {
        return '2026_11_17_000018_add_delivery_start_position';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('webhook_deliveries', 'start_position', 'BIGINT NULL');
    }
}
