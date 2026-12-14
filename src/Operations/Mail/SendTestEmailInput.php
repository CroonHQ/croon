<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

/**
 * The language `mail.test` writes its email in, if one was sent.
 */
final readonly class SendTestEmailInput
{
    public function __construct(public ?string $locale) {}
}
