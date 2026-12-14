<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Validation\Input;

/**
 * Validated input of the operations that name an update job (`id`).
 */
final readonly class UpdateJobInput
{
    public function __construct(public string $id) {}

    /**
     * @param  array<mixed>  $input
     */
    public static function parse(array $input): self
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new self((string) $id);
    }
}
