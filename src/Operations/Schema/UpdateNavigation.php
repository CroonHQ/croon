<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Navigation;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaReader;
use Croon\Users\Roles;

/**
 * Replaces the editorial menu with `items` (folders, models, links, and the
 * media library) and `hidden` (models, or `media`, shown nowhere in it).
 * Like every structural change, it needs open schema editing. Model entries
 * must name collections and singletons the schema has; what the input
 * leaves out is added as the schema adds it (`Navigation::completedWith`).
 * Roles must exist, though a role the menu already names may stay after it
 * was deleted (it shows to nobody), so deleting a role never makes the menu
 * unsavable.
 */
final readonly class UpdateNavigation extends SchemaChange
{
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private Roles $roles,
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'navigation.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Replaces the whole editorial menu and returns it; what the input leaves out is added as the schema adds it. Refused when schema editing is locked.',
            Shape::object([
                'items' => Shape::any('The folders, models, links, and media entries of the menu, as a tree; see https://croon.dev/docs/models › The editorial menu.'),
                'hidden' => Shape::list('Model IDs, or `media`, shown nowhere in the menu.', Shape::string('Model ID or `media`.'))->optional(),
            ]),
        );
    }

    public function parse(array $input): NavigationInput
    {
        $data = Navigation::withGeneratedIds($input);

        // Read against the schema when it is saved, so every error shows at once.
        return new NavigationInput(is_array($data) ? $data : []);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof NavigationInput);

        $schema = $this->editor->change(function (Schema $schema) use ($input): Schema {
            $named = $schema->navigation->roles();
            $navigation = Navigation::read(
                $input->data,
                $schema->contentModelIds(),
                fn(string $role): bool => in_array($role, $named, true) || $this->roles->exists($role),
            );

            // Saved completed, so the file holds the whole menu the sidebar shows.
            return $schema->withNavigation($navigation->completedWith($schema->contentModelIds()));
        });

        return ['navigation' => $schema->navigation];
    }
}
