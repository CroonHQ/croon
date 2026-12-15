<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Schema\Conversions\ConvertedValue;
use Croon\Schema\Conversions\ValueOutcome;

/**
 * The values of a block model's field that `RecordConversion` converts in
 * one version of a record, gathered while it walks the blocks the version
 * holds: how many, the worst outcome, the values left, and the first
 * value that fared worst, before and after, for the report's examples.
 * Mutable because the walk is recursive and adds to it at any depth.
 */
final class BlockValues
{
    public int $count = 0;

    public ?ValueOutcome $outcome = null;

    /** @var list<mixed> */
    public array $values = [];

    public mixed $before = null;

    public mixed $after = null;

    public function add(mixed $before, ConvertedValue $converted): void
    {
        $worst = $this->outcome?->worst($converted->outcome) ?? $converted->outcome;

        if ($worst !== $this->outcome) {
            $this->before = $before;
            $this->after = $converted->value;
        }

        if ($converted->value !== null) {
            $this->values[] = $converted->value;
        }

        $this->outcome = $worst;
        $this->count++;
    }
}
