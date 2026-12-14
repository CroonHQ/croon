<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Work a package does now and then without anyone asking, such as Pro
 * deleting the export files that expired: the scheduler runs it each time
 * it checks for due schedules (at most once a minute after requests, and
 * at its own address), after them, with the services as `system`. It
 * should be quick, one indexed lookup when there is nothing to do; one
 * that fails is logged and keeps neither the scheduler nor the others
 * from running. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface Housekeeping
{
    public function tidy(ExtensionServices $services): void;
}
