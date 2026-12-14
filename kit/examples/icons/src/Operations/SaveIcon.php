<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

use Acme\Icons\Icons;
use Acme\Icons\Svg;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use DateTimeInterface;

/**
 * `icons.save`: adds an icon to the set, or replaces the one with its
 * name. Fields that already hold the icon keep the markup they were saved
 * with.
 */
final readonly class SaveIcon implements Operation
{
    public function name(): string
    {
        return 'icons.save';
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
        return new Description('Adds an icon to the site’s set, or replaces the one with the same name.', Shape::object([
            'name' => Shape::string('Lowercase letters, digits, and hyphens, as sites refer to the icon.', Icons::NAME_LENGTH),
            'label' => Shape::string('What editors read beside the icon.', Icons::LABEL_LENGTH),
            'svg' => Shape::string('The icon’s SVG markup: one <svg> element, with nothing that runs.', Svg::MAX_LENGTH),
        ]));
    }

    public function parse(array $input): IconInput
    {
        $values = new Input($input);
        $name = $values->matching('name', Icons::NAME);
        $label = $values->text('label', Icons::LABEL_LENGTH);
        $svg = $values->text('svg', Svg::MAX_LENGTH);

        try {
            $values->validate();
            $errors = [];
        } catch (ValidationFailed $failed) {
            $errors = $failed->errors;
        }

        $problem = isset($errors['svg']) ? null : Svg::problem($svg);

        if ($problem !== null) {
            $errors['svg'] = $problem;
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new IconInput($name, $label, $svg);
    }

    /**
     * @param  IconInput  $input
     * @return array{icon: array{name: string, label: string, svg: string, updatedAt: string}}
     */
    public function execute(object $input, OperationContext $context): array
    {
        $icon = [
            'name' => $input->name,
            'label' => $input->label,
            'svg' => $input->svg,
            'updatedAt' => $context->now->format(DateTimeInterface::ATOM),
        ];
        (new Icons($context->services()->connection()))->save($icon);

        return ['icon' => $icon];
    }
}
