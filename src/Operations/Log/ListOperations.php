<?php

declare(strict_types=1);

namespace Croon\Operations\Log;

use Croon\Auth\Access;
use Croon\Auth\Permission;
use Croon\Content\RecordRepository;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationLog;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Pages through the operation log, newest first. Content changes show only
 * as far as the actor reaches content: entries of record operations on
 * models they cannot read (or on records that no longer exist; for an
 * operation on several records, on any of them) are left out, and
 * without full content access (every model and language) the input of
 * the record operations they see is left out too (`null`), so
 * values of languages they may not edit never show. A page may then hold
 * fewer entries than `limit`; `next` still continues after it.
 */
final readonly class ListOperations implements Operation
{
    public const int MAXIMUM_LIMIT = 100;

    public function __construct(
        private OperationLog $log,
        private RecordRepository $records,
    ) {}

    public function name(): string
    {
        return 'operations.list';
    }

    public function permission(): Permission
    {
        return Permission::ViewOperationLog;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Pages through the operation log, newest first, with `next` as the `before` of the following page. Without full content access, entries of content you cannot read are left out, so a page may hold fewer entries than `limit`.',
            Shape::object([
                'limit' => Shape::integer('How many entries to return. 50 by default.', 1, self::MAXIMUM_LIMIT)->optional(),
                'before' => Shape::uuid('ID of the entry to continue after, from `next` of the previous page.')->optional(),
            ]),
        );
    }

    public function parse(array $input): ListOperationsInput
    {
        $reader = new Input($input);
        $limit = $reader->int('limit', default: 50, min: 1, max: self::MAXIMUM_LIMIT);
        $before = $reader->uuid('before', required: false);
        $reader->validate();

        return new ListOperationsInput($limit, $before);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ListOperationsInput);

        $entries = $this->log->latest($input->limit, $input->before);
        $last = end($entries);

        return [
            'entries' => $context->actor->access->reachesAllContent() ? $entries : $this->limited($entries, $context->actor->access),
            'next' => count($entries) === $input->limit && $last !== false ? $last['id'] : null,
        ];
    }

    /**
     * The entries an actor without full content access sees.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function limited(array $entries, Access $access): array
    {
        $recordIds = [];

        foreach ($entries as $entry) {
            if (self::isRecordOperation($entry)) {
                $recordIds = [...$recordIds, ...self::recordIds($entry)];
            }
        }

        $models = $this->records->modelsOf($recordIds);
        $visible = [];

        foreach ($entries as $entry) {
            if (! self::isRecordOperation($entry)) {
                $visible[] = $entry;

                continue;
            }

            $input = is_array($entry['input'] ?? null) ? $entry['input'] : [];
            $modelIds = is_string($input['modelId'] ?? null)
                ? [$input['modelId']]
                : array_map(static fn(string $id): ?string => $models[$id] ?? null, self::recordIds($entry));
            $readable = $modelIds !== [] && array_filter($modelIds, static fn(?string $modelId): bool => $modelId === null || ! $access->scope->reads($modelId)) === [];

            if ($readable && $access->permits(Permission::ManageContent)) {
                $entry['input'] = null;
                $visible[] = $entry;
            }
        }

        return $visible;
    }

    /**
     * The records an entry's input names: `id`, or `ids` for operations on
     * several records.
     *
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    private static function recordIds(array $entry): array
    {
        $input = is_array($entry['input'] ?? null) ? $entry['input'] : [];
        $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [$input['id'] ?? null];

        return array_values(array_filter($ids, is_string(...)));
    }

    /**
     * Whether the entry's operation names records by their IDs:
     * `records.*`, and `samples.keep`.
     *
     * @param  array<string, mixed>  $entry
     */
    private static function isRecordOperation(array $entry): bool
    {
        $name = $entry['operation'] ?? null;

        return is_string($name) && (str_starts_with($name, 'records.') || $name === 'samples.keep');
    }
}
