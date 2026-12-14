<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * What an operation that saves a record's values answers (`response`): the
 * whole record, both versions in every language, as the panel shows it; or
 * a summary, the record without its values and the keys of the values that
 * changed, for an agent whose context a long record would fill.
 */
enum RecordResponse: string
{
    case Record = 'record';
    case Summary = 'summary';

    /**
     * The answer `response` in the input asks for, the whole record when it
     * is left out; null when it is not one of them.
     *
     * @param  array<mixed>  $input
     */
    public static function fromInput(array $input): ?self
    {
        $response = $input['response'] ?? self::Record->value;

        return is_string($response) ? self::tryFrom($response) : null;
    }
}
