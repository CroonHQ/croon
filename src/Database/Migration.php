<?php

declare(strict_types=1);

namespace Croon\Database;

/**
 * A change to Croon's own tables. Migrations run once per installation, in
 * the order of their identifiers, and are never edited once released. On
 * MySQL, schema statements commit on their own, so migrations use
 * `IF NOT EXISTS` and similar guards to stay safe to rerun after a failure.
 */
interface Migration
{
    /**
     * Sortable, unique identifier, such as `2026_11_14_000001_create_users`.
     */
    public function id(): string;

    public function up(Connection $connection): void;
}
