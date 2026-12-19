<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Schema\Ids;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;

/**
 * The settings of a webhook as sent to `webhooks.create` and
 * `webhooks.update`; null for those left out, which keep their value.
 * `secret` may be sent as null to remove it, so whether it was sent is kept
 * apart. The URL is never shown again once saved, so an update leaves it
 * out unless it changes it.
 */
final readonly class WebhookInput
{
    public const int NAME_MAX_LENGTH = 100;

    public const int MAX_HEADERS = 10;

    public const int MAX_DEBOUNCE_SECONDS = 60;

    public const int DEFAULT_DEBOUNCE_SECONDS = 10;

    public const int SECRET_MIN_LENGTH = 16;

    private const string HEADER_NAME = '/^[A-Za-z][A-Za-z0-9-]{0,63}$/D';

    /** Headers Croon sets itself, or that the transport must own. */
    private const string RESERVED_HEADER = '/^(host|content-length|content-type|transfer-encoding|connection|expect|user-agent|x-croon-.*)$/i';

    private const array KEYS = ['id', 'name', 'url', 'events', 'models', 'payload', 'secret', 'headers', 'allowPrivateNetwork', 'enabled', 'debounceSeconds'];

    /**
     * @param  list<WebhookEvent>|null  $events
     * @param  list<string>|null  $models
     * @param  array<string, string>|null  $headers
     */
    public function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $url,
        public ?array $events,
        public ?array $models,
        public ?PayloadFormat $payload,
        public bool $secretSent,
        public ?string $secret,
        public ?array $headers,
        public ?bool $allowPrivateNetwork,
        public ?bool $enabled,
        public ?int $debounceSeconds,
    ) {}

    /**
     * @param  array<mixed>  $input
     * @param  bool  $update  whether it changes an existing webhook (`id`, every other key optional)
     *
     * @throws ValidationFailed
     */
    public static function parse(array $input, bool $update, UrlGuard $guard): self
    {
        $errors = [];

        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::KEYS, true) || (! $update && $key === 'id')) {
                $errors[(string) $key] = 'unknown';
            }
        }

        $has = static fn(string $key): bool => array_key_exists($key, $input) || ! $update;
        $id = null;

        if ($update) {
            $id = is_string($input['id'] ?? null) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $input['id']) === 1 ? $input['id'] : null;

            if ($id === null) {
                $errors['id'] = isset($input['id']) ? 'invalid' : 'required';
            }
        }

        $name = $has('name') ? self::name($input['name'] ?? null, $errors) : null;
        $url = $has('url') ? self::url($input['url'] ?? null, $guard, $errors) : null;
        $events = $has('events') ? self::events($input['events'] ?? null, $errors) : null;
        $models = array_key_exists('models', $input) ? self::models($input['models'], $errors) : ($update ? null : []);
        $payload = null;

        if (array_key_exists('payload', $input) || ! $update) {
            $payload = PayloadFormat::tryFrom(is_string($input['payload'] ?? 'json') ? (string) ($input['payload'] ?? 'json') : '');

            if ($payload === null) {
                $errors['payload'] = 'invalid';
            }
        }

        $secret = self::secret($input['secret'] ?? null, $errors);
        $headers = array_key_exists('headers', $input) ? self::headers($input['headers'], $errors) : ($update ? null : []);
        $flags = [];

        foreach (['allowPrivateNetwork' => false, 'enabled' => true] as $key => $default) {
            $value = $input[$key] ?? ($update ? null : $default);

            if ($value !== null && ! is_bool($value)) {
                $errors[$key] = 'invalid';
            }

            $flags[$key] = is_bool($value) ? $value : null;
        }

        $debounce = $input['debounceSeconds'] ?? ($update ? null : self::DEFAULT_DEBOUNCE_SECONDS);

        if ($debounce !== null && (! is_int($debounce) || $debounce < 0 || $debounce > self::MAX_DEBOUNCE_SECONDS)) {
            $errors['debounceSeconds'] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self(
            $id,
            $name,
            $url,
            $events,
            $models,
            $payload,
            array_key_exists('secret', $input),
            $secret,
            $headers,
            $flags['allowPrivateNetwork'],
            $flags['enabled'],
            is_int($debounce) ? $debounce : null,
        );
    }

    /**
     * The input as the operation log keeps it: the URL masked, since build
     * hook URLs work as passwords.
     *
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    public static function masked(array $input): array
    {
        if (is_string($input['url'] ?? null)) {
            $input['url'] = Webhook::mask(trim($input['url']));
        }

        return $input;
    }

    /**
     * `$webhook` with the settings sent. While parts of it are unreadable
     * (encrypted by another installation), a change that leaves the URL,
     * secret, and headers alone keeps them as stored, still unreadable; one
     * that sends any of them must send every unreadable one, since a
     * webhook is never half re-entered (`url`, `secret`, or `headers`:
     * `required`). Header values, which every request carries, are kept
     * only for the address they were saved for: a change of URL sends the
     * headers again, or none, so their values are never sent to another
     * address (`headers`: `required`). The secret stays: it signs requests
     * and is never sent.
     *
     * @throws ValidationFailed
     */
    public function applyTo(Webhook $webhook, string $now): Webhook
    {
        $sent = array_keys(array_filter([
            Webhook::URL => $this->url !== null,
            Webhook::SECRET => $this->secretSent,
            Webhook::HEADERS => $this->headers !== null,
        ]));
        $unreadable = $webhook->unreadable;

        if ($unreadable !== [] && $sent !== []) {
            $missing = array_diff($unreadable, $sent);

            if ($missing !== []) {
                throw new ValidationFailed(array_fill_keys($missing, 'required'));
            }

            $unreadable = [];
        }

        if ($this->url !== null && $this->url !== $webhook->url && $webhook->headers !== [] && $this->headers === null) {
            throw new ValidationFailed([Webhook::HEADERS => 'required']);
        }

        return new Webhook(
            id: $webhook->id,
            name: $this->name ?? $webhook->name,
            url: $this->url ?? $webhook->url,
            urlDisplay: $this->url === null ? $webhook->urlDisplay : Webhook::mask($this->url),
            events: $this->events ?? $webhook->events,
            models: $this->models ?? $webhook->models,
            payload: $this->payload ?? $webhook->payload,
            secret: $this->secretSent ? $this->secret : $webhook->secret,
            secretSet: $this->secretSent ? $this->secret !== null : $webhook->secretSet,
            headers: $this->headers ?? $webhook->headers,
            allowPrivateNetwork: $this->allowPrivateNetwork ?? $webhook->allowPrivateNetwork,
            enabled: $this->enabled ?? $webhook->enabled,
            debounceSeconds: $this->debounceSeconds ?? $webhook->debounceSeconds,
            createdAt: $webhook->createdAt,
            updatedAt: $now,
            unreadable: $unreadable,
            kind: $webhook->kind,
        );
    }

    /**
     * A name as sent, trimmed; `required` or `too_long` in `$errors`.
     *
     * @param  array<string, string>  $errors
     */
    public static function name(mixed $value, array &$errors): string
    {
        $name = is_string($value) ? trim($value) : '';

        if ($name === '') {
            $errors['name'] = 'required';
        } elseif (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            $errors['name'] = 'too_long';
        }

        return $name;
    }

    /**
     * A URL as sent, trimmed, checked in form (not resolved); why it is
     * refused in `$errors` (`required`, `too_long`, or the guard's reason).
     *
     * @param  array<string, string>  $errors
     */
    public static function url(mixed $value, UrlGuard $guard, array &$errors): string
    {
        $url = is_string($value) ? trim($value) : '';

        if ($url === '') {
            $errors['url'] = 'required';

            return '';
        }

        if (strlen($url) > UrlGuard::MAX_LENGTH) {
            $errors['url'] = 'too_long';

            return '';
        }

        try {
            $guard->checkForm($url);
        } catch (UnsafeDestination $exception) {
            $errors['url'] = $exception->reason;
        }

        return $url;
    }

    /**
     * @param  array<string, string>  $errors
     * @return list<WebhookEvent>
     */
    private static function events(mixed $value, array &$errors): array
    {
        $names = Lists::uniqueStrings($value);
        $events = [];

        foreach ($names ?? [] as $name) {
            $event = WebhookEvent::tryFrom($name);

            if ($event === null || ! in_array($event, WebhookEvent::selectable(), true)) {
                $errors['events'] = 'invalid';

                return [];
            }

            $events[] = $event;
        }

        if ($names === null || $events === []) {
            $errors['events'] = $value === null || $value === [] ? 'required' : 'invalid';
        }

        return $events;
    }

    /**
     * @param  array<string, string>  $errors
     * @return list<string>
     */
    private static function models(mixed $value, array &$errors): array
    {
        $ids = Lists::uniqueStrings($value);

        if ($ids === null) {
            $errors['models'] = 'invalid';

            return [];
        }

        foreach ($ids as $index => $id) {
            if (preg_match(Ids::MODEL_PATTERN, $id) !== 1) {
                $errors["models.{$index}"] = 'invalid';
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private static function secret(mixed $value, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            $errors['secret'] = 'invalid';
        } elseif (strlen($value) < self::SECRET_MIN_LENGTH) {
            $errors['secret'] = 'too_short';
        } elseif (strlen($value) > 255) {
            $errors['secret'] = 'too_long';
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, string>
     */
    private static function headers(mixed $value, array &$errors): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MAX_HEADERS) {
            $errors['headers'] = 'invalid';

            return [];
        }

        $headers = [];

        foreach ($value as $index => $header) {
            $name = is_array($header) && is_string($header['name'] ?? null) ? trim($header['name']) : '';
            $text = is_array($header) ? ($header['value'] ?? null) : null;

            if (preg_match(self::HEADER_NAME, $name) !== 1) {
                $errors["headers.{$index}.name"] = $name === '' ? 'required' : 'invalid';
            } elseif (preg_match(self::RESERVED_HEADER, $name) === 1) {
                $errors["headers.{$index}.name"] = 'reserved';
            } elseif (array_key_exists(strtolower($name), array_change_key_case($headers))) {
                $errors["headers.{$index}.name"] = 'duplicate';
            }

            if (! is_string($text) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $text) === 1 || strlen($text) > 1000) {
                $errors["headers.{$index}.value"] = 'invalid';
            } else {
                $headers[$name] = trim($text);
            }
        }

        return $headers;
    }
}
