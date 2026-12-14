<?php

declare(strict_types=1);

namespace Croon\Operations;

use LogicException;

/**
 * What an operation tells its clients about itself: one sentence on what
 * it does and the shape of its input. Clients that discover operations
 * read it, so agents learn an operation without the docs.
 */
final readonly class Description
{
    public function __construct(
        public string $summary,
        public Shape $input,
    ) {
        if (! $input->isObject()) {
            throw new LogicException('The input of an operation is a JSON object.');
        }
    }
}
