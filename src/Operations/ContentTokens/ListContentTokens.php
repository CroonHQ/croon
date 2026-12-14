<?php

declare(strict_types=1);

namespace Croon\Operations\ContentTokens;

use Croon\Content\ContentToken;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Lists the content tokens, without their secrets.
 */
final readonly class ListContentTokens extends ContentTokenOperation
{
    public function name(): string
    {
        return 'contentTokens.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the content tokens that sites use to read the Content API, without their secrets. Needs full content access (every model and language).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        self::requireFullContent($context);

        return ['tokens' => array_map(static fn(ContentToken $token): array => $token->toArray(), $this->tokens->all())];
    }
}
