<?php

declare(strict_types=1);

namespace Croon\Install;

use RuntimeException;

/**
 * The installer ran on an installation that already has a config.php.
 */
final class AlreadyInstalled extends RuntimeException {}
