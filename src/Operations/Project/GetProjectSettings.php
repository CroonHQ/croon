<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

use Croon\Auth\Permission;
use Croon\Media\UploadLimits;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettingsEditor;

/**
 * The project's settings for any signed-in actor: name, logo, accent colour,
 * the dashboard note, and the largest upload, with `uploads`, how this
 * server takes them (`chunkBytes`; `requestBytes`, PHP's limit on one
 * request, or 0 for none; and `maxImagePixels`, the largest image it can
 * process, or null when it processes none). The sign-in screen reads the
 * first three from `GET /api/project` instead.
 */
final readonly class GetProjectSettings implements Operation
{
    public function __construct(
        private ProjectSettingsEditor $project,
        private UploadLimits $uploads = new UploadLimits(),
        private ?int $maxImagePixels = null,
    ) {}

    public function name(): string
    {
        return 'project.settings.get';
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
            'Returns the project\'s settings (name, logo, accent colour, dashboard note, limits) and how this server takes uploads.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return [
            'settings' => $this->project->get()->toArray(),
            'uploads' => [
                'chunkBytes' => $this->uploads->chunkBytes,
                'requestBytes' => $this->uploads->requestBytes,
                'maxImagePixels' => $this->maxImagePixels,
            ],
        ];
    }
}
