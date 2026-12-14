<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * How the installation sends email: `mail` (every setting but the SMTP
 * password, of which it says only whether one is stored and whether it
 * can be read here), `defaults` (the sender of what is left empty), and
 * `passwordReset` (whether people can ask for a reset email).
 */
final readonly class GetMailSettings extends MailOperation
{
    public function name(): string
    {
        return 'mail.get';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns how the installation sends email: the settings without the SMTP password (only whether one is stored), the defaults, and whether password reset emails are available.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return $this->answer($this->settings->get());
    }
}
