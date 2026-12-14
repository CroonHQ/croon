<?php

declare(strict_types=1);

namespace Croon\Install;

use RuntimeException;

/**
 * The installer was asked to install while a package is being restored
 * into this installation: only the administrator it created goes on.
 */
final class RestorePending extends RuntimeException {}
