<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Content\RecordView;

/**
 * Validated input of `records.list`, with the part of each record to
 * answer (`view`).
 */
final readonly class ListRecordsInput
{
    /**
     * @param  list<string>|null  $ids  only these records, in this order
     * @param  string|null  $search  only records whose title holds this text
     * @param  list<string>  $linked  IDs of relation fields whose linked records to name
     * @param  string|null  $sort  sort keys as the Content API names them, instead of the default order
     * @param  array<array-key, mixed>  $filter  filters by name, checked against the model when listing
     */
    public function __construct(
        public string $modelId,
        public int $limit,
        public int $offset,
        public ?array $ids = null,
        public ?string $search = null,
        public array $linked = [],
        public ?string $sort = null,
        public array $filter = [],
        public RecordView $view = new RecordView(),
    ) {}
}
