<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Schema\Locale;

/**
 * Validated input of `locales.update`.
 */
final readonly class LocalesInput
{
    /**
     * @param  non-empty-list<Locale>  $locales
     */
    public function __construct(public array $locales) {}
}
