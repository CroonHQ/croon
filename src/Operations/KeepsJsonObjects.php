<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * An operation that takes content values, whose JSON fields keep every
 * object they are sent: its input keeps held the objects an array cannot
 * tell from a list (see `Croon\Support\JsonObjects`), which other
 * operations get as arrays.
 */
interface KeepsJsonObjects {}
