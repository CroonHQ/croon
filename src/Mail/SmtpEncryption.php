<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * How the connection to an SMTP server is encrypted: upgraded with
 * STARTTLS when the server offers it (`auto`, usual on port 587; on port
 * 465 it means TLS from the start), TLS from the start (`tls`, usual on
 * port 465), or not at all (`none`, only for a server on the same machine
 * or network).
 */
enum SmtpEncryption: string
{
    case Auto = 'auto';
    case Tls = 'tls';
    case None = 'none';
}
