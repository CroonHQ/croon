<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Email from the installation, through its mail settings (Settings ›
 * Email), such as a form's submissions to the addresses it names. It is
 * sent at once, so the caller knows whether it went. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
interface ExtensionMail
{
    /**
     * Whether the installation can send email: it is not turned off, and
     * there is an address to send from.
     */
    public function ready(): bool;

    /**
     * Sends one plain-text email to every address of `$to`, from the
     * installation's sender, with `$replyTo` as where answers go.
     *
     * @param  list<string>  $to
     *
     * @throws MailFailed when it could not be handed over for delivery
     */
    public function send(array $to, string $subject, string $text, ?string $replyTo = null): void;

    /**
     * Sends one email as `send()` does, with `$html` as the version mail
     * apps show beside `$text`, which those that show no HTML show. Every
     * value put into `$html` must be escaped by the caller.
     *
     * @param  list<string>  $to
     *
     * @throws MailFailed when it could not be handed over for delivery
     */
    public function sendHtml(array $to, string $subject, string $text, string $html, ?string $replyTo = null): void;
}
