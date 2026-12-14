<?php

declare(strict_types=1);

namespace Croon\Operations\Tokens;

use Croon\Auth\ApiToken;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Lists the API tokens of the installation, without their secrets.
 */
final readonly class ListTokens implements Operation
{
    public function __construct(private ApiTokenRepository $tokens) {}

    public function name(): string
    {
        return 'tokens.list';
    }

    public function permission(): Permission
    {
        return Permission::ManageTokens;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the API tokens of the installation, without their secrets.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['tokens' => array_map(static fn(ApiToken $token): array => $token->toArray(), $this->tokens->all())];
    }
}
