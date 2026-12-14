<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Content\RecordView;

/**
 * Validated input of content operations that name one record, with what
 * those that answer it were asked to answer: the whole record or a
 * summary (`response`), the part of it a reader asked for (`view`), and
 * for those that change it, the version of its draft the change was made
 * from (`version`), null when not sent.
 */
final readonly class RecordIdInput
{
    public function __construct(
        public string $id,
        public RecordResponse $response = RecordResponse::Record,
        public RecordView $view = new RecordView(),
        public ?int $version = null,
    ) {}
}
