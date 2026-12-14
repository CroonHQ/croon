<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Croon's own tables, without their prefix: those its internal
 * migrations create, and `migrations` itself. A MySQL dump holds these and
 * those of the packages whose migrations ran here (Pro, extensions), and
 * only these, so another application whose tables share the prefix is
 * never copied or, on restore, dropped. A test checks the list against
 * the tables a fresh installation has, so a new migration's table cannot
 * be forgotten here.
 */
final class CroonTables
{
    public const array ALL = [
        'agent_connections',
        'api_tokens',
        'asset_folders',
        'assets',
        'confirmation_grants',
        'content_changes',
        'content_tokens',
        'deploy_builds',
        'job_values',
        'jobs',
        'locks',
        'login_attempts',
        'migrations',
        'oauth_clients',
        'oauth_codes',
        'operation_log',
        'package_imports',
        'record_revisions',
        'record_schedules',
        'record_values',
        'records',
        'roles',
        'schema_applications',
        'schema_migrations',
        'schema_seeders',
        'schema_snapshot',
        'schema_state',
        'sessions',
        'settings',
        'spent_refresh_tokens',
        'sync_state',
        'user_links',
        'user_preferences',
        'users',
        'webhook_deliveries',
        'webhooks',
    ];

    /**
     * The tables a dump holds among `$tables`, the database's, sorted:
     * Croon's, and `<prefix><package>_…` of the packages that recorded a
     * migration (`$migrations`, the IDs), loaded now or not.
     *
     * @param  list<string>  $tables  with their prefix
     * @param  list<string>  $migrations
     * @return list<string>
     */
    public static function among(array $tables, string $prefix, array $migrations): array
    {
        $packages = self::packages($migrations);
        $owned = array_values(array_filter($tables, static function (string $table) use ($prefix, $packages): bool {
            $name = substr($table, strlen($prefix));

            return str_starts_with($table, $prefix)
                && (in_array($name, self::ALL, true) || array_filter($packages, static fn(string $package): bool => str_starts_with($name, $package . '_')) !== []);
        }));
        sort($owned, SORT_STRING);

        return $owned;
    }

    /**
     * The packages migrations belong to: the part before the dot of
     * `pro.…` or `acme.…`; Croon's own have none.
     *
     * @param  list<string>  $migrations
     * @return list<string>
     */
    private static function packages(array $migrations): array
    {
        $packages = [];

        foreach ($migrations as $id) {
            $package = strstr($id, '.', true);

            if ($package !== false && $package !== '') {
                $packages[] = $package;
            }
        }

        return array_values(array_unique($packages));
    }
}
