<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The languages of each version of a record (`draft_locales`,
 * `published_locales`): a JSON list of language codes, or NULL for a record
 * that follows every language of the project. Existing records keep NULL,
 * so they follow every language as before. The Content API matches a
 * language in these columns directly, so they stay short text.
 */
final readonly class AddRecordLocales implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000009_add_record_locales';
    }

    public function up(Connection $connection): void
    {
        foreach (['draft_locales', 'published_locales'] as $column) {
            $connection->addColumn('records', $column, 'VARCHAR(500) NULL');
        }
    }
}
