<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

/** The icon an operation acts on, by name. */
final readonly class IconName
{
    public function __construct(public string $name) {}
}
