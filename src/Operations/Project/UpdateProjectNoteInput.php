<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

/**
 * Validated input of `project.note.update`: the note in Markdown, empty to
 * remove it.
 */
final readonly class UpdateProjectNoteInput
{
    public function __construct(public string $note) {}
}
