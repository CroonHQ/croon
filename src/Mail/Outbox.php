<?php

declare(strict_types=1);

namespace Croon\Mail;

use Psr\Log\LoggerInterface;

/**
 * Emails a request sends after its response, as webhooks go: the person
 * who asked never waits for the mail server, and how long the request took
 * says nothing about whether an email was sent. A failure is logged for
 * the admin and never reaches the person who asked. One per request.
 */
final class Outbox
{
    /** @var list<array{0: Message, 1: MailSettings}> */
    private array $queued = [];

    public function __construct(
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger,
    ) {}

    public function queue(Message $message, MailSettings $settings): void
    {
        $this->queued[] = [$message, $settings];
    }

    public function isEmpty(): bool
    {
        return $this->queued === [];
    }

    /**
     * Sends what was queued, each once.
     */
    public function send(): void
    {
        $queued = $this->queued;
        $this->queued = [];

        foreach ($queued as [$message, $settings]) {
            try {
                $this->mailer->send($message, $settings);
            } catch (MailFailed $exception) {
                $this->logger->error(sprintf('An email "%s" could not be sent: %s', $message->subject, $exception->reason));
            }
        }
    }
}
