<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * What each API token does with destructive operations outside
 * development (`destructive`): `never`, `ask`, or `always`. Tokens
 * created before ask, as agents' tokens do by default; one that a
 * deployment uses is created again as `always`.
 */
final readonly class AddTokenDestructive implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000029_add_token_destructive';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('api_tokens', 'destructive', "VARCHAR(10) NOT NULL DEFAULT 'ask'");
    }
}
