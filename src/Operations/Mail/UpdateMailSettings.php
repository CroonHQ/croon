<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Sets how the installation sends email, the whole settings at once:
 * `transport` (`php`, `smtp`, or `off`), `fromAddress` and `fromName`
 * ('' for their defaults), `panelUrl` (the address links in emails point
 * to: required, `http` or `https`, without a query), and the SMTP server's
 * `smtpHost` (required for `smtp`), `smtpPort`, `smtpEncryption` (`auto`,
 * `tls`, `none`), `smtpUsername`, and `smtpPassword`, which an empty or
 * absent value keeps and `clearSmtpPassword` removes. The operation log
 * never keeps the password. Answers as `mail.get`.
 */
final readonly class UpdateMailSettings extends MailOperation implements MasksLoggedInput
{
    public function name(): string
    {
        return 'mail.update';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Saves the mail settings, whole: keys left out take their default, except the SMTP password, which is sent only to change it or removed with `clearSmtpPassword`. Returns what `mail.get` does.',
            Shape::object([
                'transport' => Shape::enum('How email is sent; `off` disables it.', ['php', 'smtp', 'off']),
                'panelUrl' => Shape::string('Public address of the panel, used in the links of emails.', maxLength: 255),
                'fromAddress' => Shape::string('Sender email address; the default sender when empty.')->optional(),
                'fromName' => Shape::string('Sender name.', maxLength: 100)->optional(),
                'smtpHost' => Shape::string('SMTP server host; required when `transport` is `smtp`.', maxLength: 255)->optional(),
                'smtpPort' => Shape::integer('SMTP server port. 587 by default.', 1, 65535)->optional(),
                'smtpEncryption' => Shape::enum('SMTP encryption. `auto` by default.', ['auto', 'tls', 'none'])->optional(),
                'smtpUsername' => Shape::string('SMTP username.', maxLength: 255)->optional(),
                'smtpPassword' => Shape::string('New SMTP password; left out keeps the stored one.', maxLength: 255)->optional(),
                'clearSmtpPassword' => Shape::boolean('True removes the stored SMTP password. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateMailSettingsInput
    {
        return UpdateMailSettingsInput::parse($input);
    }

    public function loggedInput(array $input): array
    {
        if (array_key_exists('smtpPassword', $input)) {
            $input['smtpPassword'] = '[redacted]';
        }

        return $input;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateMailSettingsInput);
        $this->settings->save($this->settings->get(), $input->settings, $context->actor->id);

        if ($input->smtpPassword !== null || $input->clearSmtpPassword) {
            $this->settings->savePassword($input->smtpPassword, $context->actor->id);
        }

        return $this->answer($this->settings->get());
    }
}
