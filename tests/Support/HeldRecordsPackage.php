<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Auth\Actor;
use Croon\Extension\Extension;
use Croon\Extension\ExtensionServices;
use Croon\Extension\RecordHolder;
use Croon\Extension\RecordWriteGuard;
use Croon\Extension\Registry;

/**
 * A package whose record write guard keeps every record to one person,
 * as Pro's edit locks keep a record to whoever is editing it.
 */
final readonly class HeldRecordsPackage implements Extension, RecordWriteGuard
{
    public function __construct(private RecordHolder $holder) {}

    public function register(Registry $registry): void
    {
        $registry->addRecordWriteGuard($this);
    }

    public function holder(Actor $actor, string $recordId, ExtensionServices $services): ?RecordHolder
    {
        return $actor->id === $this->holder->id ? null : $this->holder;
    }
}
