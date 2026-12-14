<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

use Acme\Icons\Icons;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * `icons.delete`: removes an icon from the set. Fields that hold it keep
 * it, since their value carries its markup.
 */
final readonly class DeleteIcon implements Operation
{
    public function name(): string
    {
        return 'icons.delete';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description('Removes an icon from the site’s set. Fields that hold it keep it.', Shape::object([
            'name' => Shape::string('The name of the icon to remove.', Icons::NAME_LENGTH),
        ]));
    }

    public function parse(array $input): IconName
    {
        $values = new Input($input);
        $name = $values->text('name', Icons::NAME_LENGTH);
        $values->validate();

        return new IconName($name);
    }

    /**
     * @param  IconName  $input
     * @return array{deleted: string}
     */
    public function execute(object $input, OperationContext $context): array
    {
        if (! (new Icons($context->services()->connection()))->delete($input->name)) {
            throw new ResourceNotFound(sprintf('Icon "%s" does not exist.', $input->name));
        }

        return ['deleted' => $input->name];
    }
}
