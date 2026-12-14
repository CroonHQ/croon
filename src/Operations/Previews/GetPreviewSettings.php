<?php

declare(strict_types=1);

namespace Croon\Operations\Previews;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Previews\PreviewSettings;

/**
 * Where the site starts previews (`entryUrl`, or null when previews are not
 * set up). Everyone who edits content reads it, so the panel offers
 * previews only once the site can show them.
 */
final readonly class GetPreviewSettings implements Operation
{
    public function __construct(private PreviewSettings $settings) {}

    public function name(): string
    {
        return 'previews.settings.get';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns where the site starts previews (`entryUrl`), or null when previews are not set up.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['entryUrl' => $this->settings->entryUrl()];
    }
}
