<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

use Croon\Auth\Permission;
use Croon\Mail\Mailer;
use Croon\Mail\MailFailed;
use Croon\Mail\MailSettingsRepository;
use Croon\Mail\MailTexts;
use Croon\Mail\MailTransport;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettingsRepository;
use Croon\Users\PreferencesRepository;
use Croon\Users\UserRepository;

/**
 * Sends a test email to the admin running it, at their own address, with
 * the saved mail settings, and waits for the mail function or the SMTP
 * server to accept it, so a wrong setting shows at once. `locale` (`en`,
 * `ca`, `es`) is its language, else the admin's panel language. Answers
 * `sentTo`; refuses with 409 `mail_off` while email is off, and
 * `mail_failed` with `error`, the transport's own reason, such as the SMTP
 * server's answer. People only (`users_only`); admins only.
 */
final readonly class SendTestEmail implements ForPeople
{
    public function __construct(
        private MailSettingsRepository $settings,
        private ProjectSettingsRepository $project,
        private UserRepository $users,
        private PreferencesRepository $preferences,
        private Mailer $mailer,
    ) {}

    public function name(): string
    {
        return 'mail.test';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Sends a test email to the admin running it with the saved mail settings and waits for acceptance. Refuses with `mail_off` while email is off and `mail_failed` with the transport\'s error; people only.',
            Shape::object([
                'locale' => Shape::enum('Language of the email; the panel language of the admin when left out.', MailTexts::LOCALES)->optional(),
            ]),
        );
    }

    public function parse(array $input): SendTestEmailInput
    {
        return new SendTestEmailInput(is_string($input['locale'] ?? null) ? $input['locale'] : null);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SendTestEmailInput);
        $user = $this->users->find($context->personId()) ?? throw new ResourceNotFound('The signed-in person no longer exists.');
        $settings = $this->settings->get();

        if ($settings->transport === MailTransport::Off) {
            throw new OperationConflict('mail_off');
        }

        $project = $this->project->get()->name;
        [$subject, $text] = MailTexts::test(MailTexts::locale($input->locale, $this->preferences->find($user->id)->language), $project);

        try {
            $this->mailer->send($settings->compose($project, $user->email, $user->name, $subject, $text), $settings);
        } catch (MailFailed $exception) {
            throw new OperationConflict('mail_failed', ['error' => $exception->reason]);
        }

        return ['sentTo' => $user->email];
    }
}
