<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.create`: the model, the values to apply, and
 * the record's languages when they were sent (`localesSent`), as a list of
 * codes or null to follow every language; otherwise the model decides.
 * `publish` publishes the record once saved, and `sample` marks it as
 * sample content. `valuesUpload` names the upload that holds the values,
 * read before the change into `values`, and `response` what to answer.
 */
final readonly class CreateRecordInput
{
    /**
     * @param  array<mixed>  $values  by API name
     * @param  non-empty-list<string>|null  $locales
     */
    public function __construct(
        public string $modelId,
        public array $values,
        public bool $localesSent = false,
        public ?array $locales = null,
        public bool $publish = false,
        public bool $sample = false,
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
        return new self($this->modelId, $values, $this->localesSent, $this->locales, $this->publish, $this->sample, null, $this->response);
    }
}
