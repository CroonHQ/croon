<?php

declare(strict_types=1);

namespace Croon\License;

/**
 * What the license service answers for a key: the activation token it
 * signed, or null while the license has no domain yet, and the domains
 * the token covers.
 */
final readonly class LicenseGrant
{
    /**
     * @param  list<string>  $domains
     */
    public function __construct(
        public ?string $token,
        public array $domains,
    ) {}
}
