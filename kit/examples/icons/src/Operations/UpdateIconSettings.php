<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

use Acme\Icons\IconSettings;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * `icons.settings.update`: changes the set's settings, kept with Croon's
 * settings of packages (in the database, and in backups).
 */
final readonly class UpdateIconSettings implements Operation
{
    public function name(): string
    {
        return 'icons.settings.update';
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
        return new Description('Changes the settings of the site’s icon set.', Shape::object([
            'previewSize' => Shape::integer('How large the panel shows icons, in pixels.', IconSettings::MIN_SIZE, IconSettings::MAX_SIZE),
        ]));
    }

    public function parse(array $input): IconSettings
    {
        $values = new Input($input);
        $size = $values->int('previewSize', IconSettings::DEFAULT_SIZE, IconSettings::MIN_SIZE, IconSettings::MAX_SIZE);
        $values->validate();

        return new IconSettings($size);
    }

    /**
     * @param  IconSettings  $input
     * @return array{previewSize: int}
     */
    public function execute(object $input, OperationContext $context): array
    {
        $settings = $context->services()->settings('icons');
        $settings->set('previewSize', $input->previewSize);

        return IconSettings::read($settings);
    }
}
