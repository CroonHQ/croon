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
 * backup never holds it readable, and bound to the server it is for (host,
 * port, encryption, and username): beside another server, as in a backup
 * someone edited before restoring it, it cannot be read, so it is never
 * sent there. A password saved before passwords were bound is bound the
 * first time it is read, and a file in `storage/` that no backup carries
 * records that this was done, so an older backup cannot bring an unbound
 * one back. A setting never written, or one a later version no longer
 * accepts, has its default.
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

    /** The file, in `storage/`, that says this installation's password is bound to its server. */
    public const string BOUND_MARKER = 'mail-password-bound';

    private SettingsTable $table;

    /**
     * @param  SecretBox  $secrets  encrypts the SMTP password with the installation's secret
     * @param  string  $boundMarker  path of the `BOUND_MARKER` file
     */
    public function __construct(
        private Connection $connection,
        Clock $clock,
        private SecretBox $secrets,
        private string $boundMarker,
    ) {
        $this->table = new SettingsTable($connection, $clock);
    }

    /**
     * The repository of an installation, with its secret (`config.php`).
     */
    public static function withSecret(Connection $connection, Clock $clock, string $secret, string $storage): self
    {
        return new self($connection, $clock, new SecretBox($secret, 'settings'), $storage . '/' . self::BOUND_MARKER);
    }

    /**
     * The settings saved. The first read of an installation also binds a
     * password saved before passwords were bound (see the class), which
     * is the only thing it ever writes.
     */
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
        $host = $text(self::SMTP_HOST);
        $username = $text(self::SMTP_USERNAME);
        $port = is_int($port) && $port >= 1 && $port <= 65535 ? $port : MailSettings::DEFAULT_SMTP_PORT;
        $encryption ??= SmtpEncryption::Auto;

        return new MailSettings(
            transport: $transport ?? MailTransport::Php,
            fromAddress: filter_var($text(self::FROM_ADDRESS), FILTER_VALIDATE_EMAIL) === false ? '' : $text(self::FROM_ADDRESS),
            fromName: $text(self::FROM_NAME),
            panelUrl: MailSettings::panelAddress($text(self::PANEL_URL)),
            smtpHost: $host,
            smtpPort: $port,
            smtpEncryption: $encryption,
            smtpUsername: $username,
            smtpPassword: $this->password($stored, self::context($host, $port, $encryption, $username)),
            smtpPasswordSet: $stored !== '',
        );
    }

    /**
     * The password stored as `$stored`, which `$context` binds to its
     * server, or null when there is none or it cannot be read. One from
     * before passwords were bound is bound now, once per installation.
     */
    private function password(string $stored, string $context): ?string
    {
        $password = $stored === '' ? null : $this->secrets->decrypt($stored, $context);

        if (is_file($this->boundMarker)) {
            return $password;
        }

        if ($stored !== '' && $password === null) {
            $password = $this->secrets->decrypt($stored, self::PASSWORD_CONTEXT);

            // Not stored bound, as when it was changed meanwhile: the next read tries again.
            if ($password !== null && ! $this->table->rewrite(self::SMTP_PASSWORD, $stored, $this->secrets->encrypt($password, $context))) {
                return $password;
            }
        }

        // From here on, an unbound password an older backup brings back is not read: only
        // once the password is kept bound, so not when the transaction of this read is undone.
        // A folder that cannot be written keeps reading it: nothing else can be done here.
        $this->connection->afterCommit(function (): void {
            @touch($this->boundMarker);
        });

        return $password;
    }

    /**
     * What a password's ciphertext is bound to: its place and its server.
     */
    private static function context(string $host, int $port, SmtpEncryption $encryption, string $username): string
    {
        return self::PASSWORD_CONTEXT . '@' . json_encode(
            [strtolower($host), $port, $encryption->value, $username],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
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
     * Stores a new SMTP password, encrypted for the server saved, or
     * removes it (null). Save the server first.
     */
    public function savePassword(?string $password, string $actorId): void
    {
        $server = $this->get();
        $context = self::context($server->smtpHost, $server->smtpPort, $server->smtpEncryption, $server->smtpUsername);

        $this->table->write(self::SMTP_PASSWORD, $password === null || $password === '' ? '' : $this->secrets->encrypt($password, $context), $actorId);
    }
}
