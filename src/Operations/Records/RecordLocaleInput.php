<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.addLocale` and `records.removeLocale`: the
 * record, the language, the version of its draft the change was made
 * from, and, when adding, the language to copy values from (null to start
 * empty), and what to answer.
 */
final readonly class RecordLocaleInput
{
    public function __construct(
        public string $id,
        public string $locale,
        public int $version,
        public ?string $copyFrom = null,
        public RecordResponse $response = RecordResponse::Record,
    ) {}
}
