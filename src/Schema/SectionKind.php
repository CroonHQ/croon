<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * How a section of a model's layout shows its fields: a tab of the record
 * editor, or a group of fields that can be collapsed.
 */
enum SectionKind: string
{
    case Tab = 'tab';
    case Group = 'group';
}
