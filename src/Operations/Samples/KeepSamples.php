<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Records\RecordIdsInput;
use Croon\Operations\Records\RecordOperation;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Schema;

/**
 * Keeps sample records (`ids`, 1 to `MAXIMUM` at a time) as real content:
 * their mark goes, so `samples.delete` leaves them. Someone in development
 * may turn a sample into content worth keeping, where saving it does not
 * end the mark (see `RecordRepository::saveDraft()`). It runs in every
 * environment, for whoever may edit the records, and nothing marks them
 * again. Every record must be of a model the actor may edit, or nothing is
 * kept (`forbidden`). Each result says `kept`, `not_sample` for a record
 * that is not one, `not_found` (deleted meanwhile, or of a model the actor
 * cannot read), `converting` while its model's values are being converted,
 * or `form_records` for a form's submission, which is never a sample.
 */
final readonly class KeepSamples extends RecordOperation
{
    /** Records kept in one request at most. */
    public const int MAXIMUM = 25;

    public function name(): string
    {
        return 'samples.keep';
    }

    public function describe(): Description
    {
        return new Description(
            'Keeps sample records as real content: they stop being samples, so `samples.delete` leaves them, and they cannot be marked as samples again. Nothing else of them changes. Returns a result per record (`kept`, `not_sample`, `not_found`, `converting`, or `form_records`). Refuses everything when one record is of a model the actor may not edit.',
            Shape::object([
                'ids' => Shape::list('IDs of the sample records to keep, each once; at most 25 at a time.', Shape::uuid('ID of a record.')),
            ]),
        );
    }

    public function parse(array $input): RecordIdsInput
    {
        return self::recordIds($input, self::MAXIMUM);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdsInput);
        $scope = $context->actor->access->scope;

        foreach ($this->records->findMany($input->ids) as $record) {
            if ($scope->reads($record->modelId) && ! $scope->allows($record->modelId, ContentAction::Edit)) {
                throw new OperationDenied('forbidden');
            }
        }

        $schema = $this->schema->load();
        $results = array_map(fn(string $id): array => ['id' => $id, 'status' => $this->keep($id, $context, $schema)], $input->ids);

        return [
            'results' => $results,
            'kept' => count(array_filter($results, static fn(array $result): bool => $result['status'] === 'kept')),
        ];
    }

    /**
     * Keeps one record and says how it went.
     *
     * @throws OperationDenied `forbidden` without `content.manage`
     */
    private function keep(string $id, OperationContext $context, Schema $schema): string
    {
        try {
            [$record, $model] = $this->load($id, $context, ContentAction::Edit, $schema);
        } catch (ResourceNotFound) {
            return 'not_found';
        } catch (OperationConflict) {
            return 'converting';
        } catch (OperationDenied $exception) {
            return $exception->reason === 'form_records' ? 'form_records' : throw $exception;
        }

        if (! $record->sample) {
            return 'not_sample';
        }

        $this->records->keep($record, $model);

        return 'kept';
    }
}
