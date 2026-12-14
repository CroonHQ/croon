<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.patch`: the record (`targetId`), the text
 * edits to make in order, whether to publish the record once saved, what
 * to answer, and the version of its draft the edits were made from, null
 * when not sent.
 */
final readonly class PatchRecordInput
{
    /**
     * @param  non-empty-list<TextEdit>  $edits
     */
    public function __construct(
        public string $targetId,
        public array $edits,
        public bool $publish,
        public RecordResponse $response,
        public ?int $version = null,
    ) {}
}
