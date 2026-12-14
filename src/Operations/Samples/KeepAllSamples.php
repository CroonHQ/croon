<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Converts the sample records of a model (`modelId`), or of every model
 * the actor may edit records in, into real content, as `samples.keep`
 * converts each: their mark goes, so `samples.delete` leaves them, and nothing
 * marks them again. The sample files they use stay with them, since
 * `samples.delete` only takes files nothing uses. It works a batch at a
 * time, so it fits a shared host's time limit: the answer says how many
 * are `remaining`, and the call is repeated until none are.
 */
final readonly class KeepAllSamples extends SampleModelsOperation
{
    /** Records kept in one call. */
    public const int BATCH = 100;

    public function name(): string
    {
        return 'samples.keepAll';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function describe(): Description
    {
        return new Description(
            'Keeps the sample records of a model, or of every model, as real content, up to 100 per call: repeat it while `remaining` is above 0. They stop being samples, so `samples.delete` leaves them, and they cannot be marked as samples again.',
            Shape::object([
                'modelId' => Shape::string('ID of the model whose sample records are kept; those of every model when left out.')->optional(),
            ]),
        );
    }


    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SampleModelsInput);
        $models = array_column(self::sampleModels($input, $this->schema->load(), $context, ContentAction::Edit), null, 'id');
        $kept = 0;

        foreach ($this->records->samples(array_keys($models), self::BATCH) as $record) {
            $this->assertWritable($record->modelId);
            $this->records->keep($record, $models[$record->modelId]);
            $kept++;
        }

        $counts = array_intersect_key($this->records->sampleCounts(), $models);

        return [
            'kept' => $kept,
            'remaining' => array_sum(array_column($counts, 'samples')),
        ];
    }

}
