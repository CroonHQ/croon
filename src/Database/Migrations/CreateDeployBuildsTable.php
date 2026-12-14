<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The builds a site reported to its deploys' report addresses
 * (`Croon\Deploys\DeployBuild`): where each stands, whether Croon started
 * it (`run_id`, the run whose hook it followed) or it came from elsewhere,
 * and where the change log stood when it started (`start_position`), so a
 * succeeded build counts as pending exactly the changes made after that.
 * Backups leave its rows out, as they leave out the deliveries.
 */
final readonly class CreateDeployBuildsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_28_000001_create_deploy_builds';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('deploy_builds') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                deploy_id CHAR(36) NOT NULL,
                status VARCHAR(10) NOT NULL,
                source VARCHAR(10) NOT NULL,
                run_id CHAR(36) NULL,
                reason VARCHAR(200) NULL,
                start_position BIGINT NULL,
                started_at VARCHAR(19) NULL,
                finished_at VARCHAR(19) NULL,
                updated_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
        $connection->createIndex('deploy_builds_deploy', 'deploy_builds', ['deploy_id', 'id']);
    }
}
