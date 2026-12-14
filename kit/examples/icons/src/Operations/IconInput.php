<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

/** An icon as `icons.save` takes it, checked. */
final readonly class IconInput
{
    public function __construct(
        public string $name,
        public string $label,
        public string $svg,
    ) {}
}
