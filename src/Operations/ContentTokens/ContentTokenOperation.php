<?php

declare(strict_types=1);

namespace Croon\Operations\ContentTokens;

use Croon\Auth\Permission;
use Croon\Content\ContentTokenRepository;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;

/**
 * Base of the operations on content tokens. A content token reads every
 * model and language through the Content API, so managing them needs
 * `tokens.manage` and full content access: a role limited to some models
 * or languages would otherwise hand out more than it reaches.
 */
abstract readonly class ContentTokenOperation implements Operation
{
    public function __construct(protected ContentTokenRepository $tokens) {}

    public function permission(): Permission
    {
        return Permission::ManageTokens;
    }

    /**
     * @throws OperationDenied `forbidden` without full content access
     */
    protected static function requireFullContent(OperationContext $context): void
    {
        if (! $context->actor->access->reachesAllContent()) {
            throw new OperationDenied('forbidden');
        }
    }
}
