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
 * Replaces the project's note to its team, shown on the dashboard: Markdown
 * up to 10,000 characters, stored as written (the panel sanitizes what it
 * renders); empty removes it. Admins and developers.
 */
final readonly class UpdateProjectNote implements Operation
{
    public function __construct(private ProjectSettingsEditor $project) {}

    public function name(): string
    {
        return 'project.note.update';
    }

    public function permission(): Permission
    {
        return Permission::EditProjectNote;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Replaces the project\'s note to its team, shown on the dashboard; an empty note removes it.',
            Shape::object([
                'note' => Shape::string('The note in Markdown; empty to remove it.', maxLength: ProjectSettings::NOTE_MAX_LENGTH),
            ]),
        );
    }

    public function parse(array $input): UpdateProjectNoteInput
    {
        $note = $input['note'] ?? null;

        if (! is_string($note)) {
            throw new ValidationFailed(['note' => 'required']);
        }

        $note = trim(str_replace(["\r\n", "\r"], "\n", $note));

        if (mb_strlen($note) > ProjectSettings::NOTE_MAX_LENGTH) {
            throw new ValidationFailed(['note' => 'too_long']);
        }

        return new UpdateProjectNoteInput($note);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateProjectNoteInput);

        return ['settings' => $this->project->updateNote($input->note, $context->actor->id)->toArray()];
    }
}
