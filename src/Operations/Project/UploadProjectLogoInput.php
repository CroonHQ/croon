<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

use Croon\Project\ProjectImage;

/**
 * Validated input of `project.logo.upload`: which image it replaces, the
 * decoded image, and the media type the client declares for it.
 */
final readonly class UploadProjectLogoInput
{
    public function __construct(
        public ProjectImage $image,
        public string $bytes,
        public string $type,
    ) {}
}
