<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;

/**
 * The editorial menu as the actor sees it, for the panel's sidebar: the
 * folders and links shown to their role, the models their content scope
 * reads, and the media library when they may open it (`content.manage`, as
 * `assets.list` asks). Any signed-in actor may read it; someone without
 * content access gets an empty menu. Hiding entries arranges the sidebar
 * only: the content scope decides what can be read, whatever the menu
 * shows.
 */
final readonly class GetNavigation implements Operation
{
    public function __construct(private LiveSchema $schema) {}

    public function name(): string
    {
        return 'navigation.get';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns the editorial menu as the current actor sees it: the folders, models, links, media library, and forms their role shows, and `hidden`, which holds `forms` when the menu hides the forms. Any signed-in actor may read it.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $schema = $this->schema->load();
        $access = $context->actor->access;
        $content = $access->permits(Permission::ManageContent);
        $reads = static fn(string $modelId): bool => $content && $access->scope->allows($modelId, ContentAction::Read);

        return $schema->navigation->visibleTo($context->actor->role, $reads, $content, $access->permits(Permission::ManageForms));
    }
}
