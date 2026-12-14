<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * The entry class of a package that adds to Croon: the core itself, Pro,
 * or an extension Pro loads. Part of the extension contract (see
 * https://croon.dev/docs/extensions), which only grows within a major version.
 */
interface Extension
{
    /**
     * Adds what the package offers. It runs once per request, before
     * anything is read, so it only registers: it reads no files, database,
     * or network.
     */
    public function register(Registry $registry): void;
}
