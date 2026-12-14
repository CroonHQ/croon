<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Models whose definition may not change for now, such as one whose values
 * are being converted to a new field type, and the models its new fields
 * point at. The schema editor refuses changes to them with `converting`.
 */
interface ModelLocks
{
    /**
     * @return list<string> model IDs
     */
    public function lockedModels(): array;
}
