<?php

declare(strict_types=1);

namespace Croon\Safeguards;

/**
 * What a client that can ask the person behind an agent sends with a
 * call: the code of the confirmation they gave, or none when it has not
 * asked yet. Clients with nobody to ask, such as a script calling the
 * admin API, send no confirmation at all.
 */
final readonly class Confirmation
{
    public function __construct(public ?string $code = null) {}
}
