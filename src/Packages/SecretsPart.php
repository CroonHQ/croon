<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Auth\DestructiveCalls;
use Croon\Mail\MailSettings;
use Croon\Mail\MailSettingsRepository;
use Croon\Mail\MailTransport;
use Croon\Mail\SmtpEncryption;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Croon\Webhooks\WebhookKind;
use Croon\Webhooks\WebhookRepository;

/**
 * Secrets in a complete package, opt-in and encrypted
 * (`private/secrets.json`): the webhooks and the deploys' build hooks
 * with their URLs, signing secrets, and header values, decrypted from
 * this installation's secret so another one can encrypt them with its
 * own; the email settings with the SMTP password; and the hashes of API
 * and content tokens (the tokens themselves were never stored). The
 * installation's own `secret` in `config.php` never travels.
 *
 * Importing replaces this installation's webhooks and deploys with the
 * package's, and its email settings but the panel address, which belongs
 * to each installation; tokens are written by their UUID, so tokens only
 * here keep working, and an API token whose role is not here is skipped
 * (`role_missing`).
 */
final readonly class SecretsPart
{
    public const array API_TOKEN_COLUMNS = ['id', 'token_hash', 'name', 'role', 'read_only', 'destructive', 'created_by', 'created_at', 'last_used_at'];

    public const array CONTENT_TOKEN_COLUMNS = ['id', 'token_hash', 'name', 'preview', 'created_by', 'created_at', 'last_used_at'];

    public function __construct(
        private WebhookRepository $webhooks,
        private MailSettingsRepository $mail,
        private TableRows $rows,
    ) {}

    /**
     * @return array{webhooks: list<array<string, mixed>>, mail: array<string, mixed>, apiTokens: list<array<string, string|int|null>>, contentTokens: list<array<string, string|int|null>>}
     */
    public function export(): array
    {
        $webhooks = [];

        foreach ($this->webhooks->all() as $webhook) {
            // A part encrypted by another installation's secret cannot be carried.
            if ($webhook->unreadable === [] && $webhook->url !== null) {
                $webhooks[] = [
                    'id' => $webhook->id,
                    'kind' => $webhook->kind->value,
                    'name' => $webhook->name,
                    'url' => $webhook->url,
                    'events' => array_map(static fn(WebhookEvent $event): string => $event->value, $webhook->events),
                    'models' => $webhook->models,
                    'payload' => $webhook->payload->value,
                    'secret' => $webhook->secret,
                    'headers' => (object) $webhook->headers,
                    'allowPrivateNetwork' => $webhook->allowPrivateNetwork,
                    'enabled' => $webhook->enabled,
                    'debounceSeconds' => $webhook->debounceSeconds,
                    'createdAt' => $webhook->createdAt,
                    'updatedAt' => $webhook->updatedAt,
                ];
            }
        }

        $mail = $this->mail->get();

        return [
            'webhooks' => $webhooks,
            'mail' => [
                'transport' => $mail->transport->value,
                'fromAddress' => $mail->fromAddress,
                'fromName' => $mail->fromName,
                'smtpHost' => $mail->smtpHost,
                'smtpPort' => $mail->smtpPort,
                'smtpEncryption' => $mail->smtpEncryption->value,
                'smtpUsername' => $mail->smtpUsername,
                'smtpPassword' => $mail->smtpPassword,
            ],
            'apiTokens' => $this->rows->all('api_tokens', self::API_TOKEN_COLUMNS),
            'contentTokens' => $this->rows->all('content_tokens', self::CONTENT_TOKEN_COLUMNS),
        ];
    }

    /**
     * @param  array<mixed>  $data  as `export()` wrote it
     * @return array{webhooks: int, mail: bool, apiTokens: int, contentTokens: int, skipped: list<array{name: string, reason: string}>}
     *
     * @throws PackageRefused `package_invalid` when an entry is not one this format writes
     */
    public function import(array $data, string $actorId): array
    {
        $webhooks = array_map(self::webhook(...), TableRows::listed($data, 'webhooks'));

        foreach ($this->webhooks->all() as $existing) {
            $this->webhooks->delete($existing->id);
        }

        foreach ($webhooks as $webhook) {
            $this->webhooks->save($webhook, $actorId);
        }

        $mail = is_array($data['mail'] ?? null) ? $data['mail'] : null;

        if ($mail !== null) {
            $this->importMail($mail, $actorId);
        }

        $tokens = ['api_tokens' => [self::API_TOKEN_COLUMNS, 'apiTokens'], 'content_tokens' => [self::CONTENT_TOKEN_COLUMNS, 'contentTokens']];
        $counts = ['apiTokens' => 0, 'contentTokens' => 0];
        $skipped = [];

        foreach ($tokens as $table => [$columns, $key]) {
            foreach (TableRows::listed($data, $key) as $entry) {
                $row = TableRows::only(self::withDestructive($entry, $table), $columns) ?? throw new PackageRefused('package_invalid');
                $holder = $this->rows->idWhere($table, 'token_hash', (string) $row['token_hash']);

                // An API token whose role is not here would act with a role nobody defined.
                if (array_key_exists('role', $row) && ! $this->rows->roleExists((string) $row['role'])) {
                    $skipped[] = ['name' => (string) $row['name'], 'reason' => 'role_missing'];
                } elseif ($holder === null || $holder === $row['id']) {
                    $this->rows->upsert($table, $row);
                    $counts[$key]++;
                }
            }
        }

        return ['webhooks' => count($webhooks), 'mail' => $mail !== null, 'apiTokens' => $counts['apiTokens'], 'contentTokens' => $counts['contentTokens'], 'skipped' => $skipped];
    }

    /**
     * An API token's entry with what it does with destructive operations:
     * `ask`, as tokens do by default, when the package predates the
     * setting or holds a value this version does not know.
     *
     * @param  array<mixed>  $entry
     * @return array<mixed>
     */
    private static function withDestructive(array $entry, string $table): array
    {
        if ($table !== 'api_tokens') {
            return $entry;
        }

        $value = $entry['destructive'] ?? null;

        return ['destructive' => is_string($value) && DestructiveCalls::tryFrom($value) !== null ? $value : DestructiveCalls::Ask->value] + $entry;
    }

    /**
     * @param  array<mixed>  $mail
     */
    private function importMail(array $mail, string $actorId): void
    {
        $before = $this->mail->get();
        $text = static fn(string $key): string => is_string($mail[$key] ?? null) ? $mail[$key] : '';
        $port = $mail['smtpPort'] ?? null;

        $this->mail->save($before, new MailSettings(
            MailTransport::tryFrom($text('transport')) ?? $before->transport,
            filter_var($text('fromAddress'), FILTER_VALIDATE_EMAIL) === false ? '' : $text('fromAddress'),
            mb_substr($text('fromName'), 0, MailSettings::FROM_NAME_MAX_LENGTH),
            $before->panelUrl,
            mb_substr($text('smtpHost'), 0, MailSettings::TEXT_MAX_LENGTH),
            is_int($port) && $port >= 1 && $port <= 65535 ? $port : MailSettings::DEFAULT_SMTP_PORT,
            SmtpEncryption::tryFrom($text('smtpEncryption')) ?? SmtpEncryption::Auto,
            mb_substr($text('smtpUsername'), 0, MailSettings::TEXT_MAX_LENGTH),
        ), $actorId);
        $this->mail->savePassword(is_string($mail['smtpPassword'] ?? null) ? $mail['smtpPassword'] : null, $actorId);
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws PackageRefused
     */
    private static function webhook(array $data): Webhook
    {
        $text = static fn(string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;
        [$id, $name, $url, $createdAt, $updatedAt] = [$text('id'), $text('name'), $text('url'), $text('createdAt'), $text('updatedAt')];
        $kind = WebhookKind::tryFrom($text('kind') ?? '');
        $payload = PayloadFormat::tryFrom($text('payload') ?? '');
        $listed = is_array($data['events'] ?? null) ? $data['events'] : [null];
        $events = array_values(array_filter(array_map(static fn(mixed $event): ?WebhookEvent => is_string($event) ? WebhookEvent::tryFrom($event) : null, $listed)));
        $models = is_array($data['models'] ?? null) ? array_values(array_filter($data['models'], is_string(...))) : null;
        $headers = is_array($data['headers'] ?? null) ? array_filter($data['headers'], static fn(mixed $value, int|string $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH) : null;
        $debounce = $data['debounceSeconds'] ?? null;

        if ($id === null || $name === null || $url === null || $createdAt === null || $updatedAt === null || $kind === null || $payload === null
            || count($events) !== count($listed) || $models === null || $headers === null || ! is_int($debounce)) {
            throw new PackageRefused('package_invalid');
        }

        $secret = $text('secret');

        return new Webhook(
            $id,
            $name,
            $url,
            Webhook::mask($url),
            $events,
            $models,
            $payload,
            $secret,
            $secret !== null,
            $headers,
            ($data['allowPrivateNetwork'] ?? null) === true,
            ($data['enabled'] ?? null) === true,
            $debounce,
            $createdAt,
            $updatedAt,
            kind: $kind,
        );
    }
}
