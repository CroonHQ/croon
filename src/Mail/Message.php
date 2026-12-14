<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * One email from the installation to one person, or to several addresses
 * (`alsoTo`), such as those a form notifies, with an optional address
 * answers go to (`replyTo`). It is plain text, with an HTML version beside
 * it when `html` holds one, for the mail apps that show it. The sender
 * comes from the mail settings (`MailSettings::compose()`), the same for
 * every email of the installation.
 */
final readonly class Message
{
    /**
     * @param  string  $toName  the person's name, '' when unknown
     * @param  list<string>  $alsoTo  more addresses it goes to, without names
     */
    public function __construct(
        public string $fromAddress,
        public string $fromName,
        public string $to,
        public string $toName,
        public string $subject,
        public string $text,
        public array $alsoTo = [],
        public ?string $replyTo = null,
        public ?string $html = null,
    ) {}
}
