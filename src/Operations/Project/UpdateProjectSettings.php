<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettings;
use Croon\Project\ProjectSettingsEditor;
use Croon\Validation\ValidationFailed;

/**
 * Changes the project's `name` (up to 60 characters), `accentColor`
 * (`#rrggbb`, or null for the panel's own), `maxUploadMb` (the largest
 * file the media library accepts, 1 to 2048 megabytes), `keepBackups`
 * (how many backups to keep, 1 to 50; older ones are deleted when the
 * next one finishes), or `keepRevisions` (how many revisions each record
 * keeps, 1 to 500; older ones go on its next write); keys left out keep
 * their value. Admins only.
 */
final readonly class UpdateProjectSettings implements Operation
{
    public function __construct(private ProjectSettingsEditor $project) {}

    public function name(): string
    {
        return 'project.settings.update';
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
            'Changes the project\'s name, accent colour, and limits; keys left out keep their value. Unknown keys are refused.',
            Shape::object([
                'name' => Shape::string('Name of the project.', maxLength: ProjectSettings::NAME_MAX_LENGTH)->optional(),
                'accentColor' => Shape::string('Accent colour as `#rrggbb`, or null for the panel\'s own.')->nullable()->optional(),
                'maxUploadMb' => Shape::integer('Largest file the media library accepts, in megabytes.', 1, ProjectSettings::MAX_UPLOAD_MB)->optional(),
                'keepBackups' => Shape::integer('How many backups to keep; older ones are deleted when the next finishes.', 1, ProjectSettings::MAX_KEEP_BACKUPS)->optional(),
                'keepRevisions' => Shape::integer('How many revisions each record keeps; older ones go on its next write.', 1, ProjectSettings::MAX_KEEP_REVISIONS)->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateProjectSettingsInput
    {
        $errors = [];

        foreach (array_keys($input) as $key) {
            if (! in_array($key, ['name', 'accentColor', 'maxUploadMb', 'keepBackups', 'keepRevisions'], true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        $name = null;

        if (array_key_exists('name', $input)) {
            $name = is_string($input['name']) ? trim($input['name']) : '';

            if ($name === '') {
                $errors['name'] = 'required';
            } elseif (mb_strlen($name) > ProjectSettings::NAME_MAX_LENGTH) {
                $errors['name'] = 'too_long';
            }
        }

        $color = $input['accentColor'] ?? null;
        $color = is_string($color) ? strtolower(trim($color)) : $color;

        if ($color !== null && (! is_string($color) || preg_match(ProjectSettings::COLOR_PATTERN, $color) !== 1)) {
            $errors['accentColor'] = 'invalid';
        }

        $maxUpload = $input['maxUploadMb'] ?? null;

        if (array_key_exists('maxUploadMb', $input) && (! is_int($maxUpload) || $maxUpload < 1 || $maxUpload > ProjectSettings::MAX_UPLOAD_MB)) {
            $errors['maxUploadMb'] = 'invalid';
        }

        $keepBackups = $input['keepBackups'] ?? null;

        if (array_key_exists('keepBackups', $input) && (! is_int($keepBackups) || $keepBackups < 1 || $keepBackups > ProjectSettings::MAX_KEEP_BACKUPS)) {
            $errors['keepBackups'] = 'invalid';
        }

        $keepRevisions = $input['keepRevisions'] ?? null;

        if (array_key_exists('keepRevisions', $input) && (! is_int($keepRevisions) || $keepRevisions < 1 || $keepRevisions > ProjectSettings::MAX_KEEP_REVISIONS)) {
            $errors['keepRevisions'] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new UpdateProjectSettingsInput(
            $name,
            array_key_exists('accentColor', $input),
            is_string($color) ? $color : null,
            is_int($maxUpload) ? $maxUpload : null,
            is_int($keepBackups) ? $keepBackups : null,
            is_int($keepRevisions) ? $keepRevisions : null,
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateProjectSettingsInput);

        return ['settings' => $this->project->update($input->name, $input->setsAccentColor, $input->accentColor, $input->maxUploadMb, $input->keepBackups, $input->keepRevisions, $context->actor->id)->toArray()];
    }
}
