<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

/**
 * Finds which model each record belongs to, so a converted relation keeps
 * only references to records of the models its new settings allow.
 */
interface RecordModels
{
    /**
     * Model IDs by record ID; records that do not exist are left out.
     *
     * @param  list<string>  $recordIds
     * @return array<string, string>
     */
    public function modelsOf(array $recordIds): array;
}
