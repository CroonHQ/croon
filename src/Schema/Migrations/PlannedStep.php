<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * One step of a migration as it would run here: the schema and model it
 * runs on (the applied schema as the steps before it leave it), and, for a
 * field step, the conversion that rewrites the values. `pending` is false
 * for a step of a migration an unfinished apply already ran.
 */
final readonly class PlannedStep
{
    public function __construct(
        public SchemaMigration $migration,
        public int $index,
        public MigrationStep $step,
        public Schema $schema,
        public Model $model,
        public ?ConversionPlan $plan,
        public bool $pending,
    ) {}

    /**
     * Names the step within the job that checks or runs it: `{id}:{index}`.
     */
    public function key(): string
    {
        return $this->migration->id . ':' . $this->index;
    }
}
