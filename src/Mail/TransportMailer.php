<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * The mailer of every installation: sends through what the mail settings
 * choose, the server's mail function or an SMTP server, and refuses while
 * email is off.
 */
final readonly class TransportMailer implements Mailer
{
    public function __construct(
        private PhpMailSender $php = new PhpMailSender(),
        private SmtpSender $smtp = new SmtpSender(),
    ) {}

    public function send(Message $message, MailSettings $settings): void
    {
        match ($settings->transport) {
            MailTransport::Php => $this->php->send($message),
            MailTransport::Smtp => $this->smtp->send($message, $settings),
            MailTransport::Off => throw new MailFailed('Email is turned off in Settings › Email.'),
        };
    }
}
