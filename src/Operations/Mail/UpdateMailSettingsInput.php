<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

use Croon\Mail\MailSettings;
use Croon\Mail\MailTransport;
use Croon\Mail\SmtpEncryption;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * The mail settings as `mail.update` takes them, whole: what is left out
 * takes its default, except the SMTP password, which is never shown and
 * so is sent only to change it (`smtpPassword`) or to remove it
 * (`clearSmtpPassword`).
 */
final readonly class UpdateMailSettingsInput
{
    /** A host name, an IPv4 address, or an IPv6 one in brackets. */
    private const string HOST = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])$/D';

    /**
     * @param  string|null  $smtpPassword  null keeps the stored one
     */
    public function __construct(
        public MailSettings $settings,
        public ?string $smtpPassword,
        public bool $clearSmtpPassword,
    ) {}

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    public static function parse(array $input): self
    {
        $reader = new Input($input);
        $errors = [];
        $transport = $reader->enum('transport', MailTransport::class);
        $fromAddress = mb_strtolower($reader->optionalText('fromAddress'));
        $fromName = $reader->optionalText('fromName', MailSettings::FROM_NAME_MAX_LENGTH);
        $panelUrl = $reader->text('panelUrl', MailSettings::TEXT_MAX_LENGTH);
        $smtpHost = $reader->optionalText('smtpHost', MailSettings::TEXT_MAX_LENGTH);
        $smtpPort = $reader->int('smtpPort', MailSettings::DEFAULT_SMTP_PORT, 1, 65535);
        $smtpEncryption = array_key_exists('smtpEncryption', $input) ? $reader->enum('smtpEncryption', SmtpEncryption::class) : SmtpEncryption::Auto;
        $smtpUsername = $reader->optionalText('smtpUsername', MailSettings::TEXT_MAX_LENGTH);
        $clear = $reader->bool('clearSmtpPassword');
        $password = $input['smtpPassword'] ?? null;

        if ($fromAddress !== '' && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            $errors['fromAddress'] = 'invalid';
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $fromName) === 1) {
            $errors['fromName'] = 'invalid';
        }

        $address = MailSettings::panelAddress($panelUrl);

        if ($panelUrl !== '' && $address === null) {
            $errors['panelUrl'] = 'invalid';
        }

        if ($smtpHost === '' && $transport === MailTransport::Smtp) {
            $errors['smtpHost'] = 'required';
        } elseif ($smtpHost !== '' && preg_match(self::HOST, $smtpHost) !== 1) {
            $errors['smtpHost'] = 'invalid';
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $smtpUsername) === 1) {
            $errors['smtpUsername'] = 'invalid';
        }

        if ($password !== null && (! is_string($password) || preg_match('/[\x00-\x1f\x7f]/', $password) === 1)) {
            $errors['smtpPassword'] = 'invalid';
        } elseif (is_string($password) && strlen($password) > MailSettings::TEXT_MAX_LENGTH) {
            $errors['smtpPassword'] = 'too_long';
        }

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors + $errors;
        }

        if ($errors !== [] || $transport === null || $smtpEncryption === null || $address === null) {
            throw new ValidationFailed($errors);
        }

        return new self(
            new MailSettings(
                transport: $transport,
                fromAddress: $fromAddress,
                fromName: $fromName,
                panelUrl: $address,
                smtpHost: $smtpHost,
                smtpPort: $smtpPort,
                smtpEncryption: $smtpEncryption,
                smtpUsername: $smtpUsername,
            ),
            is_string($password) && $password !== '' ? $password : null,
            $clear,
        );
    }
}
