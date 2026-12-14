<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * Which column of the content index a field type fills, so numbers are
 * compared and sorted as numbers and text as text.
 */
enum IndexKind
{
    case Text;
    case Number;
    case None;
}
