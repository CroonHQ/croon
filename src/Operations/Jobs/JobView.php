<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Auth\Access;
use Croon\Auth\Permission;
use Croon\Jobs\FieldConversionJob;
use Croon\Jobs\Job;

/**
 * A job as an actor may read it. Jobs are read with the schema permission
 * alone, but checks keep stored values of some records: a field
 * conversion's (`examples`) and each step of a schema apply's
 * (`migrationChecks.*.examples`). Those are left out for an actor who may
 * not read the records of their model, as content operations would refuse
 * them.
 */
final readonly class JobView
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Job $job, Access $access): array
    {
        $shown = $job->toArray();

        if ($access->reachesAllContent()) {
            return $shown;
        }

        $report = $job->report;

        if ($job->kind === FieldConversionJob::KIND && array_key_exists('examples', $report) && ! self::readsAll($access, FieldConversionJob::models($job))) {
            unset($report['examples']);
            $shown['report'] = (object) $report;
        }

        $checks = $report['migrationChecks'] ?? null;

        if (! is_array($checks)) {
            return $shown;
        }

        $models = self::stepModels($report);

        foreach ($checks as $key => $check) {
            $model = $models[$key] ?? null;

            if (is_array($check) && ($model === null || ! self::reads($access, $model))) {
                unset($check['examples']);
                $checks[$key] = $check;
            }
        }

        $report['migrationChecks'] = $checks;
        $shown['report'] = (object) $report;

        return $shown;
    }

    /**
     * Whether the actor may read the records of model `$modelId`.
     */
    private static function reads(Access $access, string $modelId): bool
    {
        return $access->permits(Permission::ManageContent) && $access->scope->reads($modelId);
    }

    /**
     * Whether the actor may read the records of every model of `$models`:
     * a block's field converts in the records of each model that holds it.
     *
     * @param  list<string>  $models
     */
    private static function readsAll(Access $access, array $models): bool
    {
        foreach ($models as $model) {
            if (! self::reads($access, $model)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The model of each migration step a report lists, by the step's key
     * (`{migration ID}:{step index}`), as `migrationChecks` names them.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, string>
     */
    private static function stepModels(array $report): array
    {
        $models = [];

        foreach (is_array($report['migrations'] ?? null) ? $report['migrations'] : [] as $migration) {
            if (! is_array($migration) || ! is_string($migration['id'] ?? null) || ! is_array($migration['steps'] ?? null)) {
                continue;
            }

            foreach ($migration['steps'] as $index => $step) {
                $model = is_array($step) && is_array($step['model'] ?? null) ? $step['model']['id'] ?? null : null;

                if (is_string($model)) {
                    $models["{$migration['id']}:{$index}"] = $model;
                }
            }
        }

        return $models;
    }
}
