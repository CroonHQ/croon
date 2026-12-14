<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Input that names one webhook or delivery: `id`.
 */
final readonly class WebhookIdInput
{
    public function __construct(public string $id) {}

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    public static function parse(array $input): self
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new self((string) $id);
    }
}
