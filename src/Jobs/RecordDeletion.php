<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Content\RecordRepository;
use Croon\Schema\Model;

/**
 * Deletes a model's records batch by batch, each as `records.delete`
 * deletes one: both versions, its index rows, and the change it makes
 * (the sync log, webhooks). Relations that pointed at them are left as
 * they are; reading skips records that no longer exist. Shared by deleting
 * a model with its records and by the migrations that do it elsewhere.
 */
final readonly class RecordDeletion
{
    public function __construct(private RecordRepository $records) {}

    /**
     * Deletes the next records of `$model` within `$limits` and returns how
     * many; 0 once none is left.
     */
    public function next(Model $model, BatchLimits $limits): int
    {
        $deleted = 0;

        foreach ($this->records->batch($model->id, null, $limits->records) as $record) {
            if (! $limits->allows($deleted)) {
                break;
            }

            $this->records->delete($record, $model);
            $deleted++;
        }

        return $deleted;
    }
}
