<?php

declare(strict_types=1);

namespace Croon\Media;

use RuntimeException;

/**
 * A file whose structure cannot be read as its type says, such as a JPEG
 * with damaged segments: refused rather than stored.
 */
final class UnreadableFile extends RuntimeException {}
