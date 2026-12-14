<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * Sends email with the installation's mail settings. Croon's own
 * interface, so nothing outside `Croon\Mail` depends on the library that
 * speaks SMTP, and tests replace it with one that only records.
 */
interface Mailer
{
    /**
     * Hands the message over for delivery and returns once it is accepted:
     * by the server's mail function or by the SMTP server. Delivery itself
     * may still fail later, in the recipient's server or spam filter.
     *
     * @throws MailFailed
     */
    public function send(Message $message, MailSettings $settings): void;
}
