<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;

/**
 * Publishes several records (`ids`, 1 to `MAXIMUM` at a time, so a request
 * fits shared hosting's time limits; clients send longer lists in batches),
 * each exactly as `records.publish` does, with the same checks, change
 * log, webhooks, and deploy count. Every record must be of a model the
 * actor may publish, or nothing is published (`forbidden`). Records that
 * cannot be published stay as they are and the rest are published: each
 * result says `published`, `invalid` with the `errors` of
 * `records.publish`, `not_found` (deleted meanwhile, or of a model the
 * actor cannot read), `converting` while its model's values are being
 * converted, `changed` when another request changed its draft while it
 * was being published, or `form_records` for a form's submission, which
 * is never published.
 */
final readonly class PublishRecords extends RecordOperation
{
    /** Records published in one request at most. */
    public const int MAXIMUM = 25;

    public function name(): string
    {
        return 'records.publishMany';
    }

    public function describe(): Description
    {
        return new Description(
            'Publishes several records, each as `records.publish` does, and returns a result per record (`published`, `invalid`, `not_found`, `converting`, `changed`, or `form_records`). Refuses everything when one record is of a model the actor may not publish.',
            Shape::object([
                'ids' => Shape::list('IDs of the records to publish, each once; at most 25 at a time.', Shape::uuid('ID of a record.')),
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
            if ($scope->reads($record->modelId) && ! $scope->allows($record->modelId, ContentAction::Publish)) {
                throw new OperationDenied('forbidden');
            }
        }

        $schema = $this->schema->load();
        $results = [];

        foreach ($input->ids as $id) {
            try {
                [$record, $model] = $this->load($id, $context, ContentAction::Publish, $schema);
                $this->publishDraft($record, $model, $schema, $context);
                $results[] = ['id' => $id, 'status' => 'published'];
            } catch (ValidationFailed $exception) {
                $results[] = ['id' => $id, 'status' => 'invalid', 'errors' => $exception->errors];
            } catch (ResourceNotFound) {
                $results[] = ['id' => $id, 'status' => 'not_found'];
            } catch (OperationConflict $exception) {
                $results[] = ['id' => $id, 'status' => $exception->reason === 'converting' ? 'converting' : 'changed'];
            } catch (OperationDenied $exception) {
                if ($exception->reason !== 'form_records') {
                    throw $exception;
                }

                $results[] = ['id' => $id, 'status' => 'form_records'];
            }
        }

        return [
            'results' => $results,
            'published' => count(array_filter($results, static fn(array $result): bool => $result['status'] === 'published')),
        ];
    }
}
