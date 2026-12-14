<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.update`: the record (`targetId`), the
 * version of its draft the change was made from, the values to apply, or
 * the upload that holds them (`valuesUpload`, read before the change into
 * `values`), whether to publish the record once saved, and what to answer.
 */
final readonly class RecordValuesInput
{
    /**
     * @param  array<mixed>  $values  by API name
     */
    public function __construct(
        public string $targetId,
        public int $version,
        public array $values,
        public bool $publish = false,
        public ?string $valuesUpload = null,
        public RecordResponse $response = RecordResponse::Record,
    ) {}

    /**
     * The same input with the values read from its upload.
     *
     * @param  array<mixed>  $values  by API name
     */
    public function withValues(array $values): self
    {
        return new self($this->targetId, $this->version, $values, $this->publish, null, $this->response);
    }
}
