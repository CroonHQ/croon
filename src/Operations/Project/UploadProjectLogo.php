<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Project\LogoFiles;
use Croon\Project\ProjectImage;
use Croon\Project\ProjectSettingsEditor;
use Croon\Validation\ValidationFailed;

/**
 * Replaces the project's logo, its logo for the dark theme, or its icon
 * (`image`) with an image sent as base64 in JSON (`data`) with its media
 * type (`type`), like any other operation input, so agents upload it the
 * same way. PNG, JPEG, or WebP, up to 1 MB, checked by its content (see
 * `LogoFiles`) and by the size and shape its place needs (see
 * `ProjectImage`). Admins only.
 */
final readonly class UploadProjectLogo implements Operation
{
    public function __construct(private ProjectSettingsEditor $project) {}

    public function name(): string
    {
        return 'project.logo.upload';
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
            sprintf(
                'Replaces the project\'s logo, its logo for the dark theme, or its icon (the browser tab\'s) with a PNG, JPEG, or WebP image up to 1 MB sent as base64; the content is checked, not the declared type. A logo is at least %d px high; an icon is square, at least %d × %d px.',
                ProjectImage::LOGO_MIN_HEIGHT,
                ProjectImage::ICON_MIN_SIZE,
                ProjectImage::ICON_MIN_SIZE,
            ),
            Shape::object([
                'data' => Shape::string('The image file encoded as base64.'),
                'type' => Shape::enum('Media type of the image.', ['image/png', 'image/jpeg', 'image/webp']),
                'image' => Shape::enum('Which image to replace: `logo` (the default), `logoDark` (shown in the dark theme instead of the logo), or `icon`.', array_column(ProjectImage::cases(), 'value'))->optional(),
            ]),
        );
    }

    public function parse(array $input): UploadProjectLogoInput
    {
        $data = $input['data'] ?? null;
        $type = $input['type'] ?? null;
        $errors = is_string($type) && $type !== '' ? [] : ['type' => 'required'];
        $image = null;

        try {
            $image = ProjectImage::fromInput($input);
        } catch (ValidationFailed $failed) {
            $errors += $failed->errors;
        }

        $bytes = false;

        if (! is_string($data) || $data === '') {
            $errors['data'] = 'required';
        } elseif (strlen($data) > 4 * (intdiv(LogoFiles::MAX_BYTES, 3) + 1)) {
            // Base64 takes four characters for every three bytes.
            $errors['data'] = 'too_large';
        } else {
            $bytes = base64_decode($data, true);
            $errors += $bytes === false ? ['data' => 'invalid'] : [];
        }

        if ($errors !== [] || ! is_string($type) || $bytes === false || $image === null) {
            throw new ValidationFailed($errors);
        }

        return new UploadProjectLogoInput($image, $bytes, $type);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UploadProjectLogoInput);

        return ['settings' => $this->project->replaceImage($input->image, $input->bytes, $input->type, $context->actor->id)->toArray()];
    }
}
