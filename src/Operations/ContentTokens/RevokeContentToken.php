<?php

declare(strict_types=1);

namespace Croon\Operations\ContentTokens;

use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Operations\Tokens\RevokeTokenInput;
use Croon\Validation\Input;

/**
 * Deletes a content token (`id`): sites using it stop reading at once.
 */
final readonly class RevokeContentToken extends ContentTokenOperation implements Destructive
{
    public function name(): string
    {
        return 'contentTokens.revoke';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a content token so sites using it stop reading at once. Needs full content access (every model and language).',
            Shape::object([
                'id' => Shape::uuid('ID of the content token.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof RevokeTokenInput);
        self::requireFullContent($context);

        foreach ($this->tokens->all() as $token) {
            if ($token->id === $input->id) {
                return sprintf('revoke the content token “%s”, so sites using it stop reading', $token->name);
            }
        }

        throw new ResourceNotFound(sprintf('Content token "%s" does not exist.', $input->id));
    }

    public function parse(array $input): RevokeTokenInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new RevokeTokenInput((string) $id);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RevokeTokenInput);
        self::requireFullContent($context);

        if (! $this->tokens->revoke($input->id)) {
            throw new ResourceNotFound(sprintf('Content token "%s" does not exist.', $input->id));
        }

        return ['revoked' => $input->id];
    }
}
