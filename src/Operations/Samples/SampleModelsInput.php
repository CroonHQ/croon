<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

/**
 * Validated input of `samples.delete` and `samples.keepAll`: the model
 * whose sample records they take, or null for those of every model.
 */
final readonly class SampleModelsInput
{
    public function __construct(public ?string $modelId) {}
}
