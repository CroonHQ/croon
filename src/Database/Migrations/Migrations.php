<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Migration;

/**
 * Every internal migration, oldest first. A release only ever appends to it.
 */
final class Migrations
{
    /**
     * @return list<Migration>
     */
    public static function all(): array
    {
        return [
            new CreateUsersTable(),
            new CreateAuthTables(),
            new CreateOperationLogTable(),
            new CreateSchemaStateTable(),
            new CreateContentTables(),
            new CreateContentTokensTable(),
            new CreateJobsTable(),
            new CreateSettingsTables(),
            new AddRecordLocales(),
            new AddRecordFirstPublished(),
            new AddUserAccounts(),
            new CreateAssetsTable(),
            new AddAssetSearchText(),
            new CreateWebhookTables(),
            new CreateContentChangesTable(),
            new CreateAssetFoldersTable(),
            new AddWebhookKind(),
            new AddDeliveryStartPosition(),
            new AddRecordPending(),
            new ClearUnpublishedPending(),
            new AddAssetWorkingCopy(),
            new AddRecordPosition(),
            new CreateSchemaSnapshotTable(),
            new CreateSchemaApplicationsTable(),
            new CreateSchemaMigrationsTable(),
            new CreateSchemaSeedersTable(),
            new CreatePackageImportsTable(),
            new CreateRecordHistoryTables(),
            new AddTokenDestructive(),
            new CreateConfirmationGrantsTable(),
            new CreateOAuthTables(),
            new AddRecordSample(),
            new AddRecordSampleEdited(),
            new AddAssetSample(),
            new CreateDeployBuildsTable(),
            new AddRecordPublishedUpdated(),
            new AddRecordVersion(),
            new CreateSpentRefreshTokensTable(),
            new AddRecordSingleton(),
            new AddAssetPlaceholder(),
        ];
    }
}
