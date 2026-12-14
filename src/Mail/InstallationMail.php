<?php

declare(strict_types=1);

namespace Croon\Mail;

use Croon\Extension\ExtensionMail;
use Croon\Extension\MailFailed as ExtensionMailFailed;
use Croon\Project\ProjectSettingsRepository;

/**
 * Email a package sends, through the installation's mail settings and
 * sender, at once rather than after the response, so the package knows
 * whether it went: the first address is the recipient, the others are
 * added to it.
 */
final readonly class InstallationMail implements ExtensionMail
{
    public function __construct(
        private MailSettingsRepository $settings,
        private Mailer $mailer,
        private ProjectSettingsRepository $project,
    ) {}

    public function ready(): bool
    {
        $settings = $this->settings->get();

        return $settings->transport !== MailTransport::Off
            && $settings->senderAddress() !== null
            && ($settings->transport !== MailTransport::Smtp || $settings->smtpHost !== '');
    }

    public function send(array $to, string $subject, string $text, ?string $replyTo = null): void
    {
        $this->deliver($to, $subject, $text, null, $replyTo);
    }

    public function sendHtml(array $to, string $subject, string $text, string $html, ?string $replyTo = null): void
    {
        $this->deliver($to, $subject, $text, $html, $replyTo);
    }

    /**
     * @param  list<string>  $to
     *
     * @throws ExtensionMailFailed
     */
    private function deliver(array $to, string $subject, string $text, ?string $html, ?string $replyTo): void
    {
        $first = array_shift($to) ?? throw new ExtensionMailFailed('An email needs an address to go to.');
        $settings = $this->settings->get();

        try {
            $message = $settings->compose($this->project->get()->name, $first, '', $subject, $text, $to, $replyTo, $html);
            $this->mailer->send($message, $settings);
        } catch (MailFailed $exception) {
            throw new ExtensionMailFailed($exception->reason, previous: $exception);
        }
    }
}
