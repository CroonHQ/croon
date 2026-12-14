<?php

declare(strict_types=1);

namespace Croon\Config;

use RuntimeException;

/**
 * config.php exists but cannot be used; the message says which setting.
 */
final class InvalidConfig extends RuntimeException {}
