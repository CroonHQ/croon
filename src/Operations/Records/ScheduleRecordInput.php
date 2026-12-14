<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use DateTimeImmutable;

/**
 * Validated input of `records.schedule`: for each action, whether the
 * input names it (`setsPublish`, `setsUnpublish`) and the time, null to
 * cancel it.
 */
final readonly class ScheduleRecordInput
{
    public function __construct(
        public string $id,
        public bool $setsPublish,
        public ?DateTimeImmutable $publishAt,
        public bool $setsUnpublish,
        public ?DateTimeImmutable $unpublishAt,
    ) {}
}
