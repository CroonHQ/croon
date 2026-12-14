<?php

declare(strict_types=1);

namespace Croon\Mail;

use RuntimeException;

/**
 * An email could not be handed over for delivery. `reason` says why in
 * words an admin can act on, such as the SMTP server's answer, and is shown
 * to admins only, never to whoever asked for the email.
 */
final class MailFailed extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Email could not be sent: ' . $reason);
    }
}
