<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Mail\Mailer;
use Croon\Mail\MailFailed;
use Croon\Mail\MailSettings;
use Croon\Mail\Message;

/**
 * A mailer that records messages instead of sending them, or refuses them
 * all with the reason a test set.
 */
final class FakeMailer implements Mailer
{
    /** @var list<Message> */
    public array $sent = [];

    public ?string $failure = null;

    public function send(Message $message, MailSettings $settings): void
    {
        if ($this->failure !== null) {
            throw new MailFailed($this->failure);
        }

        $this->sent[] = $message;
    }
}
