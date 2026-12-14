<?php

declare(strict_types=1);

namespace Croon\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Sends email through an SMTP server with Symfony Mailer's ESMTP
 * transport, which handles STARTTLS, TLS from the start, and the usual
 * ways of signing in. A failure carries the server's own answer, such as
 * a refused password, for the admin to act on.
 */
final readonly class SmtpSender
{
    /** Seconds to wait for the server: a test from the panel waits this long at most. */
    public const int TIMEOUT_SECONDS = 15;

    private const int IMPLICIT_TLS_PORT = 465;

    /**
     * @throws MailFailed
     */
    public function send(Message $message, MailSettings $settings): void
    {
        if ($settings->smtpHost === '') {
            throw new MailFailed('There is no SMTP server to send through. Enter its host in Settings › Email.');
        }

        if ($settings->smtpPasswordUnreadable()) {
            throw new MailFailed('The SMTP password was saved by another installation and cannot be read here. Enter it again in Settings › Email.');
        }

        // Port 465 speaks TLS from the start, so `auto` cannot wait for STARTTLS there.
        $implicitTls = $settings->smtpEncryption === SmtpEncryption::Tls
            || ($settings->smtpEncryption === SmtpEncryption::Auto && $settings->smtpPort === self::IMPLICIT_TLS_PORT);
        $transport = new EsmtpTransport($settings->smtpHost, $settings->smtpPort, $implicitTls);
        $transport->setAutoTls($settings->smtpEncryption === SmtpEncryption::Auto && ! $implicitTls);

        // Without this, a server that hides STARTTLS would receive the password in clear text.
        $transport->setRequireTls(
            $settings->smtpEncryption === SmtpEncryption::Auto && ! $implicitTls
            && $settings->smtpUsername !== '' && ! self::isLocal($settings->smtpHost),
        );

        if ($settings->smtpUsername !== '') {
            $transport->setUsername($settings->smtpUsername);
            $transport->setPassword($settings->smtpPassword ?? '');
        }

        $stream = $transport->getStream();

        if ($stream instanceof SocketStream) {
            $stream->setTimeout(self::TIMEOUT_SECONDS);
        }

        try {
            $transport->send(MimeMessage::from($message));
        } catch (TransportExceptionInterface $exception) {
            throw new MailFailed($exception->getMessage());
        }
    }

    private static function isLocal(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
    }
}
