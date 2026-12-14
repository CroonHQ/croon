<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Tests\Support\FakePro;

/**
 * Installs the extension kit's example extensions for the end-to-end
 * tests, never shipped: `php install-examples.php <root>` installs a Pro
 * package signed with a key made for the run that loads `hello` and
 * `icons` from `kit/examples/` (their panel code is built by the spec into
 * `extensions/<name>/panel/`).
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$paths = new Paths($argv[1] ?? '');

FakePro::install(
    $paths,
    register: '',
    extensions: '[\Croon\Extension\InstalledExtension::loaded(\'hello\', \'1.0.0\', new \Acme\Hello\HelloExtension()), \Croon\Extension\InstalledExtension::loaded(\'icons\', \'1.0.0\', new \Acme\Icons\IconsExtension())]',
);
