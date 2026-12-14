<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * An operation whose input holds values that work as secrets but are not
 * named like one, such as a webhook's URL (build hook URLs carry their key
 * in the path): the operation log stores the input as it returns it, after
 * the usual redaction.
 */
interface MasksLoggedInput extends Operation
{
    /**
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    public function loggedInput(array $input): array;
}
