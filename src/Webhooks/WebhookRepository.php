<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use Croon\Database\Connection;
use Croon\Support\SecretBox;
use JsonException;
use UnexpectedValueException;

/**
 * Stores webhooks, encrypting their URL, signing secret, and custom header
 * values with the installation's secret (`SecretBox`), each bound to its
 * row and column; the masked URL and header names are kept readable, to
 * list them without decrypting.
 */
final readonly class WebhookRepository
{
    public function __construct(
        private Connection $connection,
        private SecretBox $box,
    ) {}

    /**
     * Every webhook, by name: those of one kind, or of every kind.
     *
     * @return list<Webhook>
     */
    public function all(?WebhookKind $kind = null): array
    {
        return array_map($this->hydrate(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('webhooks')
            . ($kind === null ? '' : ' WHERE kind = :kind') . ' ORDER BY name, id',
            $kind === null ? [] : ['kind' => $kind->value],
        ));
    }

    public function find(string $id): ?Webhook
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('webhooks') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Saves a webhook. Parts it holds as unreadable keep their stored
     * ciphertext as it is: they were never decrypted here.
     */
    public function save(Webhook $webhook, string $actorId): void
    {
        $parameters = [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'url_display' => $webhook->urlDisplay,
            'events' => self::encode(array_map(static fn(WebhookEvent $event): string => $event->value, $webhook->events)),
            'models' => self::encode($webhook->models),
            'payload' => $webhook->payload->value,
            'private' => $webhook->allowPrivateNetwork ? 1 : 0,
            'enabled' => $webhook->enabled ? 1 : 0,
            'debounce' => $webhook->debounceSeconds,
            'updated_at' => $webhook->updatedAt,
        ];
        $assignments = ['name = :name', 'url_display = :url_display', 'events = :events', 'models = :models', 'payload = :payload',
            'allow_private_network = :private', 'enabled = :enabled', 'debounce_seconds = :debounce', 'updated_at = :updated_at'];
        $encrypted = [
            Webhook::URL => ['url_encrypted = :url', ['url' => $this->box->encrypt((string) $webhook->url, self::context(Webhook::URL, $webhook->id))]],
            Webhook::SECRET => ['secret_encrypted = :secret', ['secret' => $webhook->secret === null ? null : $this->box->encrypt($webhook->secret, self::context(Webhook::SECRET, $webhook->id))]],
            Webhook::HEADERS => ['header_names = :header_names, headers_encrypted = :headers', [
                'header_names' => self::encode(array_keys($webhook->headers)),
                'headers' => $webhook->headers === [] ? null : $this->box->encrypt(self::encode($webhook->headers), self::context(Webhook::HEADERS, $webhook->id)),
            ]],
        ];

        foreach ($encrypted as $part => [$assignment, $values]) {
            if (! in_array($part, $webhook->unreadable, true)) {
                $assignments[] = $assignment;
                $parameters += $values;
            }
        }

        $table = $this->connection->table('webhooks');
        $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE id = :id", ['id' => $webhook->id]);

        if ((int) (is_numeric($exists) ? $exists : 0) > 0) {
            $this->connection->execute("UPDATE {$table} SET " . implode(', ', $assignments) . ' WHERE id = :id', $parameters);

            return;
        }

        $this->connection->execute(
            "INSERT INTO {$table} (id, kind, name, url_encrypted, url_display, events, models, payload, secret_encrypted, header_names, headers_encrypted,"
            . ' allow_private_network, enabled, debounce_seconds, created_by, created_at, updated_at)'
            . ' VALUES (:id, :kind, :name, :url, :url_display, :events, :models, :payload, :secret, :header_names, :headers,'
            . ' :private, :enabled, :debounce, :actor, :created_at, :updated_at)',
            $parameters + ['kind' => $webhook->kind->value, 'actor' => $actorId, 'created_at' => $webhook->createdAt],
        );
    }

    /**
     * Deletes a webhook with its deliveries.
     */
    public function delete(string $id): void
    {
        $this->connection->execute('DELETE FROM ' . $this->connection->table('webhook_deliveries') . ' WHERE webhook_id = :id', ['id' => $id]);
        $this->connection->execute('DELETE FROM ' . $this->connection->table('webhooks') . ' WHERE id = :id', ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrate(array $row): Webhook
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Webhook row has no "%s".', $column));
        $events = [];

        foreach (self::decode($text('events')) as $event) {
            $case = is_string($event) ? WebhookEvent::tryFrom($event) : null;

            if ($case !== null) {
                $events[] = $case;
            }
        }

        $id = $text('id');
        $unreadable = [];
        $url = $this->box->decrypt($text('url_encrypted'), self::context(Webhook::URL, $id));

        if ($url === null) {
            $unreadable[] = Webhook::URL;
        }

        $secret = null;

        if (is_string($row['secret_encrypted'] ?? null)) {
            $secret = $this->box->decrypt($row['secret_encrypted'], self::context(Webhook::SECRET, $id));

            if ($secret === null) {
                $unreadable[] = Webhook::SECRET;
            }
        }

        $headers = [];

        foreach (self::decode($text('header_names')) as $name) {
            if (is_string($name)) {
                $headers[$name] = '';
            }
        }

        if (is_string($row['headers_encrypted'] ?? null)) {
            $plain = $this->box->decrypt($row['headers_encrypted'], self::context(Webhook::HEADERS, $id));

            if ($plain === null) {
                $unreadable[] = Webhook::HEADERS;
            } else {
                foreach (self::decode($plain) as $name => $value) {
                    $headers[(string) $name] = is_string($value) ? $value : '';
                }
            }
        }

        return new Webhook(
            id: $id,
            name: $text('name'),
            url: $url,
            urlDisplay: $text('url_display'),
            events: $events,
            models: array_values(array_filter(self::decode($text('models')), is_string(...))),
            payload: PayloadFormat::tryFrom($text('payload')) ?? PayloadFormat::Json,
            secret: $secret,
            secretSet: is_string($row['secret_encrypted'] ?? null),
            headers: $headers,
            allowPrivateNetwork: (bool) filter_var($row['allow_private_network'] ?? false, FILTER_VALIDATE_BOOL),
            enabled: (bool) filter_var($row['enabled'] ?? false, FILTER_VALIDATE_BOOL),
            debounceSeconds: is_numeric($row['debounce_seconds'] ?? null) ? (int) $row['debounce_seconds'] : 0,
            createdAt: $text('created_at'),
            updatedAt: $text('updated_at'),
            unreadable: $unreadable,
            kind: WebhookKind::tryFrom(is_string($row['kind'] ?? null) ? $row['kind'] : '') ?? WebhookKind::Webhook,
        );
    }

    /**
     * Where a ciphertext belongs, bound to it as associated data.
     */
    private static function context(string $part, string $id): string
    {
        return "webhooks/{$part}/{$id}";
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($value) ? $value : [];
    }
}
