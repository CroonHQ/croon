<?php

declare(strict_types=1);

namespace Croon\Extension;

use Closure;
use Croon\Content\RecordChange;
use Croon\Content\RecordObserver;

/**
 * Tells a package's `RecordWatcher` of record writes as the core's
 * observers are told, with the services packages are given, built only
 * when a write happens.
 */
final readonly class WatchedRecords implements RecordObserver
{
    /**
     * @param  Closure(): ExtensionServices  $services
     */
    public function __construct(
        private RecordWatcher $watcher,
        private Closure $services,
    ) {}

    public function recordChanged(RecordChange $change): void
    {
        $this->watcher->recordChanged($change, ($this->services)());
    }
}
