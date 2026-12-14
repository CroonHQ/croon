<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * Sends email through PHP's `mail()`, which hands it to the server's own
 * mail system: no settings needed, and available on almost every shared
 * host. Symfony Mailer no longer offers it, and its sendmail transport
 * needs `proc_open`, which shared hosts often disable. Hosts that disable
 * `mail()` itself are told apart, so the admin knows to choose SMTP.
 */
final readonly class PhpMailSender
{
    /** A sender address safe to pass to the mail system as its envelope sender (`-f`). */
    private const string ENVELOPE_SENDER = '/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$/D';

    /**
     * @param  string  $function  the function that hands email over: `mail`, or another in tests
     */
    public function __construct(private string $function = 'mail') {}

    /**
     * @throws MailFailed
     */
    public function send(Message $message): void
    {
        $send = $this->function;

        // Hosts turn mail() off with `disable_functions`, which removes it.
        if (! is_callable($send)) {
            throw new MailFailed('This server has turned off PHP\'s mail function. Send through an SMTP server instead, or ask the host to turn it on.');
        }

        $email = MimeMessage::from($message);
        $headers = $email->getPreparedHeaders();
        $to = $headers->get('To')?->getBodyAsString() ?? '';
        $subject = $headers->get('Subject')?->getBodyAsString() ?? '';
        $headers->remove('To');
        $headers->remove('Subject');
        // The body part's own headers (its type and encoding) join the
        // message's; mail() takes the body apart from every header.
        [$partHeaders, $body] = explode("\r\n\r\n", $email->getBody()->toString(), 2) + [1 => ''];
        $parameters = preg_match(self::ENVELOPE_SENDER, $message->fromAddress) === 1 ? '-f' . $message->fromAddress : '';
        $accepted = $send($to, $subject, $body, $headers->toString() . $partHeaders, $parameters);

        if ($accepted !== true) {
            throw new MailFailed('The server\'s mail function did not accept the email. Its mail system may not be set up: send through an SMTP server instead.');
        }
    }
}
