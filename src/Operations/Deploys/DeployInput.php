<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Deploys\Deploy;
use Croon\Operations\Webhooks\WebhookInput;
use Croon\Validation\ValidationFailed;
use Croon\Webhooks\UrlGuard;
use Croon\Webhooks\Webhook;

/**
 * The settings of a deploy as sent to `deploys.create` and `deploys.update`;
 * null for those left out, which keep their value. Its name and URL follow
 * the webhooks' rules; `runOnPublish` is off unless sent. The URL is never shown again once saved, so an
 * update leaves it out unless it changes it.
 */
final readonly class DeployInput
{
    private const array KEYS = ['id', 'name', 'url', 'allowPrivateNetwork', 'runOnPublish'];

    public function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $url,
        public ?bool $allowPrivateNetwork,
        public ?bool $runOnPublish = null,
    ) {}

    /**
     * @param  array<mixed>  $input
     * @param  bool  $update  whether it changes an existing deploy (`id`, every other key optional)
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

        $name = $has('name') ? WebhookInput::name($input['name'] ?? null, $errors) : null;
        $url = $has('url') ? WebhookInput::url($input['url'] ?? null, $guard, $errors) : null;
        $private = $input['allowPrivateNetwork'] ?? ($update ? null : false);

        if ($private !== null && ! is_bool($private)) {
            $errors['allowPrivateNetwork'] = 'invalid';
        }

        $onPublish = $input['runOnPublish'] ?? ($update ? null : false);

        if ($onPublish !== null && ! is_bool($onPublish)) {
            $errors['runOnPublish'] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($id, $name, $url, is_bool($private) ? $private : null, is_bool($onPublish) ? $onPublish : null);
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
        return WebhookInput::masked($input);
    }

    /**
     * `$deploy` with the settings sent. A URL encrypted by another
     * installation stays as stored until a new one is sent.
     */
    public function applyTo(Deploy $deploy, string $now): Deploy
    {
        return new Deploy(
            id: $deploy->id,
            name: $this->name ?? $deploy->name,
            url: $this->url ?? $deploy->url,
            urlDisplay: $this->url === null ? $deploy->urlDisplay : Webhook::mask($this->url),
            allowPrivateNetwork: $this->allowPrivateNetwork ?? $deploy->allowPrivateNetwork,
            urlUnreadable: $this->url === null && $deploy->urlUnreadable,
            createdAt: $deploy->createdAt,
            updatedAt: $now,
            runOnPublish: $this->runOnPublish ?? $deploy->runOnPublish,
        );
    }
}
