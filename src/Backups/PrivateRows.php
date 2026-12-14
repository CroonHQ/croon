<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\JobState;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageImport;

/**
 * Rows a backup's database never holds, on both drivers: panel sessions,
 * failed sign-in attempts, invitation and password reset links (each a way
 * into an account while it lasts), the working values of a field conversion's
 * check and every job still checking, which could not go on without them or
 * its work files (a check that resumed would compare against nothing and miss
 * clashes; someone starts it again instead), backup and package jobs
 * themselves, which would point at work files a restored copy does not have
 * (a restore tells by its own job which of the two databases is there), and
 * webhook deliveries, so a copy restored elsewhere (a staging site) never
 * calls a production site's deploy hook with what was queued here, and the
 * builds sites reported to their deploys, which belong to the sites this
 * installation deploys; nor the sync change log's epoch, so a restored copy
 * starts a new one and sites' sync cursors from before the restore start
 * over. Token hashes stay: they are not the tokens, and restoring keeps
 * integrations working. Webhook secrets stay encrypted with the
 * installation's secret, which `config.php` keeps out of every backup.
 */
final class PrivateRows
{
    /** Tables, without their prefix, copied with their structure but no rows. */
    public const array EMPTIED_TABLES = ['sessions', 'login_attempts', 'user_links', 'oauth_codes', 'job_values', 'webhook_deliveries', 'deploy_builds'];

    /** Job kinds left out of the `jobs` table: those whose work files a restored copy lacks. */
    public const array JOB_KINDS = [BackupBuilder::KIND, BackupVerifier::KIND, BackupRestorer::KIND, PackageBuilder::KIND, PackageImport::KIND];

    /**
     * The condition rows of `$table` (without its prefix) must meet to be
     * kept, or null to keep them all; `false` when none is kept.
     */
    public static function keepCondition(string $table): string|false|null
    {
        if (in_array($table, self::EMPTIED_TABLES, true)) {
            return false;
        }

        return match ($table) {
            'jobs' => "kind NOT IN ('" . implode("', '", self::JOB_KINDS) . "') AND state <> '" . JobState::Checking->value . "'",
            // A restored log gets a new epoch, so older sync cursors expire.
            'sync_state' => "name <> 'epoch'",
            default => null,
        };
    }
}
