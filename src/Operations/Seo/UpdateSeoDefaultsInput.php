<?php

declare(strict_types=1);

namespace Croon\Operations\Seo;

/**
 * Input of `seo.defaults.update`: the keys to change, as sent; their
 * values are checked against the languages, models, and assets when the
 * change runs.
 */
final readonly class UpdateSeoDefaultsInput
{
    /**
     * @param  array<mixed>  $changes
     */
    public function __construct(public array $changes) {}
}
