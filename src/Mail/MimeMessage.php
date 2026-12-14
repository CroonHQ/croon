<?php

declare(strict_types=1);

namespace Croon\Mail;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface;

/**
 * Turns a message into MIME with Symfony's Mime component, which encodes
 * names and subjects in any language and never lets a value break out of
 * its header, whatever it holds.
 */
final class MimeMessage
{
    /**
     * @throws MailFailed when an address is not one, or a header cannot be written
     */
    public static function from(Message $message): Email
    {
        try {
            $email = (new Email())
                ->from(new Address($message->fromAddress, $message->fromName))
                ->to(new Address($message->to, $message->toName), ...array_map(static fn(string $address): Address => new Address($address), $message->alsoTo))
                ->subject($message->subject)
                ->text($message->text, 'utf-8');
            $email = $message->html === null ? $email : $email->html($message->html, 'utf-8');

            return $message->replyTo === null ? $email : $email->replyTo(new Address($message->replyTo));
        } catch (ExceptionInterface $exception) {
            throw new MailFailed($exception->getMessage());
        }
    }
}
