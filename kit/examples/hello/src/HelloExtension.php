<?php

declare(strict_types=1);

namespace Acme\Hello;

use Croon\Extension\Extension;
use Croon\Extension\Registry;

/**
 * The smallest extension there is: one operation of the admin API,
 * `hello.say`, and the panel code of a screen that calls it and shows its
 * answer. Croon Pro loads it from `extensions/hello/`.
 */
final readonly class HelloExtension implements Extension
{
    public function register(Registry $registry): void
    {
        $registry->addOperation(new SayHello());
        $registry->addPanelModule('extensions/hello/panel/main.js');
    }
}
