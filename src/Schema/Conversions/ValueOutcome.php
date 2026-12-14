<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

/**
 * What converting one stored value did to it, from best to worst.
 */
enum ValueOutcome: string
{
    /** The value means the same in the new type. */
    case Kept = 'kept';

    /** The value was rewritten and may have lost something (formatting, a time, a decimal). */
    case Changed = 'changed';

    /** No valid value was left; the field is empty in that record. */
    case Cleared = 'cleared';

    /**
     * The worse of two outcomes, so a record is reported by what happened
     * to the value that fared worst.
     */
    public function worst(self $other): self
    {
        $order = [self::Kept, self::Changed, self::Cleared];

        return array_search($other, $order, true) > array_search($this, $order, true) ? $other : $this;
    }
}
