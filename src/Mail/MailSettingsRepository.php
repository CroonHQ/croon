<?php

declare(strict_types=1);

namespace Croon\Mail;

use Croon\Database\Connection;
use Croon\Database\SettingsTable;
use Croon\Support\Clock;
use Croon\Support\SecretBox;

/**
 * Reads and writes the mail settings in the `settings` table, one
 * `mail.*` row per setting with who changed it last. The SMTP password is
 * stored encrypted with the installation's secret, so a database copy or a
 * backup never holds it readable. A setting never written, or one a later
 * version no longer accepts, has its default.
 */
final readonly class MailSettingsRepository
{
    private const string TRANSPORT = 'mail.transport';

    private const string FROM_ADDRESS = 'mail.fromAddress';

    private const string FROM_NAME = 'mail.fromName';

    private const string PANEL_URL = 'mail.panelUrl';

    private const string SMTP_HOST = 'mail.smtpHost';

    private const string SMTP_PORT = 'mail.smtpPort';

    private const string SMTP_ENCRYPTION = 'mail.smtpEncryption';

    private const string SMTP_USERNAME = 'mail.smtpUsername';

    private const string SMTP_PASSWORD = 'mail.smtpPassword';

    /** Where the encrypted password is stored, bound to its ciphertext. */
    private const string PASSWORD_CONTEXT = 'settings/' . self::SMTP_PASSWORD;

    private SettingsTable $table;

    /**
     * @param  SecretBox  $secrets  encrypts the SMTP password with the installation's secret
     */
    public function __construct(
        Connection $connection,
        Clock $clock,
        private SecretBox $secrets,
    ) {
        $this->table = new SettingsTable($connection, $clock);
    }

    /**
     * The repository of an installation, with its secret (`config.php`).
     */
    public static function withSecret(Connection $connection, Clock $clock, string $secret): self
    {
        return new self($connection, $clock, new SecretBox($secret, 'settings'));
    }

    public function get(): MailSettings
    {
        $values = $this->table->read([
            self::TRANSPORT,
            self::FROM_ADDRESS,
            self::FROM_NAME,
            self::PANEL_URL,
            self::SMTP_HOST,
            self::SMTP_PORT,
            self::SMTP_ENCRYPTION,
            self::SMTP_USERNAME,
            self::SMTP_PASSWORD,
        ]);
        $text = static fn(string $name): string => is_string($values[$name] ?? null) ? $values[$name] : '';
        $transport = MailTransport::tryFrom($text(self::TRANSPORT));
        $encryption = SmtpEncryption::tryFrom($text(self::SMTP_ENCRYPTION));
        $port = $values[self::SMTP_PORT] ?? null;
        $stored = $text(self::SMTP_PASSWORD);

        return new MailSettings(
            transport: $transport ?? MailTransport::Php,
            fromAddress: filter_var($text(self::FROM_ADDRESS), FILTER_VALIDATE_EMAIL) === false ? '' : $text(self::FROM_ADDRESS),
            fromName: $text(self::FROM_NAME),
            panelUrl: MailSettings::panelAddress($text(self::PANEL_URL)),
            smtpHost: $text(self::SMTP_HOST),
            smtpPort: is_int($port) && $port >= 1 && $port <= 65535 ? $port : MailSettings::DEFAULT_SMTP_PORT,
            smtpEncryption: $encryption ?? SmtpEncryption::Auto,
            smtpUsername: $text(self::SMTP_USERNAME),
            smtpPassword: $stored === '' ? null : $this->secrets->decrypt($stored, self::PASSWORD_CONTEXT),
            smtpPasswordSet: $stored !== '',
        );
    }

    /**
     * Stores every setting but the password that differs from `$before`,
     * recording who changed it.
     */
    public function save(MailSettings $before, MailSettings $after, string $actorId): void
    {
        $changes = array_filter([
            self::TRANSPORT => [$before->transport->value, $after->transport->value],
            self::FROM_ADDRESS => [$before->fromAddress, $after->fromAddress],
            self::FROM_NAME => [$before->fromName, $after->fromName],
            self::PANEL_URL => [$before->panelUrl, $after->panelUrl],
            self::SMTP_HOST => [$before->smtpHost, $after->smtpHost],
            self::SMTP_PORT => [$before->smtpPort, $after->smtpPort],
            self::SMTP_ENCRYPTION => [$before->smtpEncryption->value, $after->smtpEncryption->value],
            self::SMTP_USERNAME => [$before->smtpUsername, $after->smtpUsername],
        ], static fn(array $pair): bool => $pair[0] !== $pair[1]);

        foreach ($changes as $name => [, $value]) {
            $this->table->write($name, $value, $actorId);
        }
    }

    /**
     * Stores a new SMTP password, encrypted, or removes it (null).
     */
    public function savePassword(?string $password, string $actorId): void
    {
        $this->table->write(
            self::SMTP_PASSWORD,
            $password === null || $password === '' ? '' : $this->secrets->encrypt($password, self::PASSWORD_CONTEXT),
            $actorId,
        );
    }
}
