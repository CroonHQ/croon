<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Told of every structural change the schema editor writes, inside the
 * operation's transaction.
 */
interface SchemaObserver
{
    public function schemaChanged(Schema $after): void;
}
