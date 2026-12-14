<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

/**
 * Validated input of `locales.check`: a language code.
 */
final readonly class LocaleCodeInput
{
    public function __construct(public string $code) {}
}
