<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * No operation has the requested name.
 */
final class UnknownOperation extends RuntimeException {}
