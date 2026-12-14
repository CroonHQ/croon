<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

/**
 * Validated input of `samples.generate`: the model, how many sample
 * records to make, and whether to publish them.
 */
final readonly class GenerateSamplesInput
{
    public function __construct(
        public string $modelId,
        public int $count,
        public bool $publish,
    ) {}
}
