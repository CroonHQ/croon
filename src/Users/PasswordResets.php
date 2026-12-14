<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Authenticator;
use Croon\Database\Connection;
use Croon\Mail\MailSettings;
use Croon\Mail\MailTexts;
use Croon\Mail\Outbox;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Support\Clock;

/**
 * Password resets people ask for themselves, from the sign-in screen. An
 * active person with the email gets the same link an admin would issue
 * (`UserAdministration::resetLink()`: once, for 24 hours, replacing the one
 * before), logged as `auth.request_password_reset` and emailed after the
 * response; anyone else, a suspended person (`SignInLimit`) included,
 * gets nothing. The caller answers the same either way, so nobody learns
 * from it who has an account.
 */
final readonly class PasswordResets
{
    public function __construct(
        private UserRepository $users,
        private UserAdministration $people,
        private PreferencesRepository $preferences,
        private Authenticator $authenticator,
        private OperationLog $log,
        private Connection $connection,
        private Outbox $outbox,
        private Clock $clock,
        private SignInLimit $limit,
    ) {}

    /**
     * Issues and queues a reset email for the active person with `$email`,
     * if there is one, written in `$locale`, else in their panel language.
     *
     * @param  MailSettings  $settings  settings that offer resets (`resetAvailable()`)
     */
    public function request(string $email, ?string $locale, MailSettings $settings, string $projectName): void
    {
        $user = $this->users->findByEmail($email);

        if ($user === null || ! $user->isActive() || $this->limit->suspends($user) || $settings->panelUrl === null || $settings->senderAddress() === null) {
            return;
        }

        $secret = $this->connection->transaction(function () use ($user): string {
            [, $secret] = $this->people->resetLink($user->id);
            $this->log->record('auth.request_password_reset', $this->authenticator->person($user), Outcome::Succeeded, [], 0, $this->clock->now());

            return $secret;
        });
        [$subject, $text] = MailTexts::passwordReset(
            MailTexts::locale($locale, $this->preferences->find($user->id)->language),
            $user->name,
            $user->email,
            $projectName,
            "{$settings->panelUrl}/admin/reset/{$secret}",
        );

        $this->outbox->queue($settings->compose($projectName, $user->email, $user->name, $subject, $text), $settings);
    }
}
