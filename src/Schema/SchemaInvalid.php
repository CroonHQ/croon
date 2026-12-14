<?php

declare(strict_types=1);

namespace Croon\Schema;

use RuntimeException;

/**
 * The schema files cannot be used. `errors` maps a file and a JSON path,
 * such as `models/news.json: fields.2.type`, to an error code, and `lines`
 * maps the same keys to the line of the file where the path is, when the
 * file could be read.
 */
final class SchemaInvalid extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     * @param  array<string, int>  $lines
     */
    public function __construct(
        public readonly array $errors,
        public readonly array $lines = [],
    ) {
        parent::__construct('The schema files are invalid: ' . implode(', ', array_map(
            static fn(string $where, string $code): string => "{$where} ({$code})",
            array_keys($errors),
            $errors,
        )));
    }
}
