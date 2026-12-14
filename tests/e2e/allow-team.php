<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Tests\Support\FakePro;

/**
 * Lets several people sign in to the end-to-end tests' installation, as an
 * activated Croon Pro does, never shipped: `php allow-team.php <root>`
 * installs a Pro package that registers a team and Pro's operations on
 * people and roles (`TeamPackage`), without Pro's panel code. An
 * installation that already has a Pro package keeps it.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$paths = new Paths($argv[1] ?? '');

if (! is_dir($paths->pro())) {
    FakePro::install($paths, register: '(new \Croon\Tests\Support\TeamPackage())->register($registry);');
}
