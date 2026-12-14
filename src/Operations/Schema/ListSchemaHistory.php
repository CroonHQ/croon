<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\SchemaApplications;
use Croon\Validation\Input;

/**
 * Pages through the history of applied schema changes, newest first: what
 * applied them (pending changes, or an installation made from a package or
 * with the example), when, where, by whom, from which hash to which, what
 * changed, the backup made before, and how many records were left invalid.
 * `next` continues after the page (`before`), as `operations.list` does.
 */
final readonly class ListSchemaHistory implements Operation
{
    public const int MAXIMUM_LIMIT = 100;

    public function __construct(private SchemaApplications $history) {}

    public function name(): string
    {
        return 'schema.history';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Pages through the history of applied schema changes, newest first; `next` is the `before` of the following page.',
            Shape::object([
                'limit' => Shape::integer('Number of entries per page, 20 by default.', minimum: 1, maximum: self::MAXIMUM_LIMIT)->optional(),
                'before' => Shape::uuid('ID of the last entry of the previous page, its `next`.')->optional(),
            ]),
        );
    }

    public function parse(array $input): SchemaHistoryInput
    {
        $reader = new Input($input);
        $limit = $reader->int('limit', default: 20, min: 1, max: self::MAXIMUM_LIMIT);
        $before = $reader->uuid('before', required: false);
        $reader->validate();

        return new SchemaHistoryInput($limit, $before);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaHistoryInput);
        $entries = $this->history->latest($input->limit, $input->before);
        $last = end($entries);

        return [
            'applications' => array_map(static function (array $entry): array {
                $entry['summary']['counts'] = (object) $entry['summary']['counts'];

                return $entry;
            }, $entries),
            'next' => count($entries) === $input->limit && $last !== false ? $last['id'] : null,
        ];
    }
}
