<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * How the installation sends email, kept in the `settings` table so admins
 * change it from the panel (Settings › Email).
 *
 * `panelUrl` is the installation's trusted address (scheme, host, and base
 * path, without a trailing slash): links in emails are built only from it,
 * never from the address a request came in by, which anyone can forge with
 * a `Host` header to send a person a password reset link that leaks to
 * their own site. The installer records it; installations from before it
 * did have none until an admin saves these settings. The sender's address
 * and name are what the admin entered, '' for their defaults:
 * `noreply@` the host of the panel's address, and the project's name.
 *
 * The SMTP password is held decrypted here and never leaves the server:
 * `toArray()` says only whether one is stored, and whether it could not
 * be read (encrypted by another installation, from a restored backup) and
 * must be entered again.
 */
final readonly class MailSettings
{
    public const int DEFAULT_SMTP_PORT = 587;

    public const int FROM_NAME_MAX_LENGTH = 100;

    public const int TEXT_MAX_LENGTH = 255;

    /**
     * @param  string|null  $smtpPassword  null when none is stored or it cannot be read
     * @param  bool  $smtpPasswordSet  whether one is stored, readable or not
     */
    public function __construct(
        public MailTransport $transport = MailTransport::Php,
        public string $fromAddress = '',
        public string $fromName = '',
        public ?string $panelUrl = null,
        public string $smtpHost = '',
        public int $smtpPort = self::DEFAULT_SMTP_PORT,
        public SmtpEncryption $smtpEncryption = SmtpEncryption::Auto,
        public string $smtpUsername = '',
        public ?string $smtpPassword = null,
        public bool $smtpPasswordSet = false,
    ) {}

    /**
     * An address as the panel's trusted one: `http` or `https`, a host, an
     * optional port and path, nothing else, and no trailing slash; null
     * when it is not one.
     */
    public static function panelAddress(string $url): ?string
    {
        $url = rtrim(trim($url), '/');

        // Whitespace, control characters, backslashes, queries, and fragments never belong in it.
        if ($url === '' || strlen($url) > self::TEXT_MAX_LENGTH || preg_match('/[\s\x00-\x1f\x7f\\\\?#]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === '' || isset($parts['user'])) {
            return null;
        }

        return $url;
    }

    /**
     * Whether people can ask for a password reset link by email: email is
     * on, and links have an address to point to.
     */
    public function resetAvailable(): bool
    {
        return $this->transport !== MailTransport::Off && $this->panelUrl !== null;
    }

    /**
     * Whether the stored SMTP password cannot be read on this installation.
     */
    public function smtpPasswordUnreadable(): bool
    {
        return $this->smtpPasswordSet && $this->smtpPassword === null;
    }

    /**
     * The address emails come from when the admin entered none:
     * `noreply@` the host of the panel's address, or null without one.
     */
    public function defaultFromAddress(): ?string
    {
        $host = $this->panelUrl === null ? null : parse_url($this->panelUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? 'noreply@' . strtolower(trim($host, '[]')) : null;
    }

    /**
     * The address emails come from, or null when there is none to use.
     */
    public function senderAddress(): ?string
    {
        return $this->fromAddress !== '' ? $this->fromAddress : $this->defaultFromAddress();
    }

    /**
     * The name emails come from: the one entered, else the project's.
     */
    public function senderName(string $projectName): string
    {
        return $this->fromName !== '' ? $this->fromName : $projectName;
    }

    /**
     * A message from the installation's sender to one person, or with
     * `$alsoTo` to more addresses, with `$replyTo` where answers go, and
     * with `$html` as the version beside the text.
     *
     * @param  list<string>  $alsoTo
     *
     * @throws MailFailed when there is no address to send from: none was entered, and there is no panel address to take one from
     */
    public function compose(string $projectName, string $to, string $toName, string $subject, string $text, array $alsoTo = [], ?string $replyTo = null, ?string $html = null): Message
    {
        $from = $this->senderAddress() ?? throw new MailFailed('There is no address to send from. Enter the panel address or a sender address in Settings › Email.');

        return new Message($from, $this->senderName($projectName), $to, $toName, $subject, $text, $alsoTo, $replyTo, $html);
    }

    /**
     * The settings as the admin API shows them: everything but the
     * password itself.
     *
     * @return array{transport: string, fromAddress: string, fromName: string, panelUrl: string|null, smtpHost: string, smtpPort: int, smtpEncryption: string, smtpUsername: string, smtpPasswordSet: bool, smtpPasswordUnreadable: bool}
     */
    public function toArray(): array
    {
        return [
            'transport' => $this->transport->value,
            'fromAddress' => $this->fromAddress,
            'fromName' => $this->fromName,
            'panelUrl' => $this->panelUrl,
            'smtpHost' => $this->smtpHost,
            'smtpPort' => $this->smtpPort,
            'smtpEncryption' => $this->smtpEncryption->value,
            'smtpUsername' => $this->smtpUsername,
            'smtpPasswordSet' => $this->smtpPasswordSet,
            'smtpPasswordUnreadable' => $this->smtpPasswordUnreadable(),
        ];
    }
}
