<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * How the installation sends email: through the server's own mail
 * function (`mail()`, set up on almost every shared host), through an SMTP
 * server, or not at all.
 */
enum MailTransport: string
{
    case Php = 'php';
    case Smtp = 'smtp';
    case Off = 'off';
}
