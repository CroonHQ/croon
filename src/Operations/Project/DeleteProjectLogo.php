<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Project\ProjectImage;
use Croon\Project\ProjectSettingsEditor;

/**
 * Removes the project's logo, its logo for the dark theme, or its icon
 * (`image`), and its file. Without a logo the panel shows the project's
 * initial again; without one for the dark theme, the logo shows in both;
 * without an icon, the tab shows the initial. Removing an image that is
 * not set changes nothing. Admins only.
 */
final readonly class DeleteProjectLogo implements Operation
{
    public function __construct(private ProjectSettingsEditor $project) {}

    public function name(): string
    {
        return 'project.logo.delete';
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
        return new Description(
            'Removes the project\'s logo, its logo for the dark theme, or its icon, and its file: without a logo the panel shows the project\'s initial, without a dark one the logo shows in both themes, and without an icon the tab shows the initial. Removing an image that is not set changes nothing.',
            Shape::object([
                'image' => Shape::enum('Which image to remove: `logo` (the default), `logoDark`, or `icon`.', array_column(ProjectImage::cases(), 'value'))->optional(),
            ]),
        );
    }

    public function parse(array $input): ProjectImage
    {
        return ProjectImage::fromInput($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ProjectImage);

        return ['settings' => $this->project->removeImage($input, $context->actor->id)->toArray()];
    }
}
