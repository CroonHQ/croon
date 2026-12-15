<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * One step of a migration as it would run here: the schema and model it
 * runs on (the applied schema as the steps before it leave it), the
 * models whose records it goes through (`models`: its model's, or for a
 * field of a block model those that may hold its blocks), and, for a
 * field step, the conversion that rewrites the values. `pending` is false
 * for a step of a migration an unfinished apply already ran.
 */
final readonly class PlannedStep
{
    /**
     * @param  list<string>  $models
     */
    public function __construct(
        public SchemaMigration $migration,
        public int $index,
        public MigrationStep $step,
        public Schema $schema,
        public Model $model,
        public ?ConversionPlan $plan,
        public bool $pending,
        public array $models,
    ) {}

    /**
     * Names the step within the job that checks or runs it: `{id}:{index}`.
     */
    public function key(): string
    {
        return $this->migration->id . ':' . $this->index;
    }
}
