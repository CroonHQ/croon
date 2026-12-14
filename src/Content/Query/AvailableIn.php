<?php

declare(strict_types=1);

namespace Croon\Content\Query;

/**
 * Restricts a query to records available in one language (`code`): those
 * that follow every language, those whose list has it, and those whose
 * list holds none of the project's languages (`projectCodes`) any more,
 * which follow every language again (see `RecordLocales`).
 */
final readonly class AvailableIn
{
    /**
     * @param  non-empty-list<string>  $projectCodes
     */
    public function __construct(
        public string $code,
        public array $projectCodes,
    ) {}
}
