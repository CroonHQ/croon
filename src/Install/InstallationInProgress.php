<?php

declare(strict_types=1);

namespace Croon\Install;

use RuntimeException;

/**
 * Another request is running the installer at this moment.
 */
final class InstallationInProgress extends RuntimeException {}
