<?php

declare(strict_types=1);

namespace Croon\Operations\Previews;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Previews\PreviewEntry;
use Croon\Previews\PreviewSettings;
use Croon\Seo\WebAddress;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Sets where the site starts previews (`entryUrl`: an absolute `http` or
 * `https` address without a fragment), or turns previews off with an empty
 * one. Admins only, as the site's other integrations.
 */
final readonly class UpdatePreviewSettings implements Operation
{
    public function __construct(private PreviewSettings $settings) {}

    public function name(): string
    {
        return 'previews.settings.update';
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
            'Sets where the site starts previews, or turns previews off with an empty address.',
            Shape::object([
                'entryUrl' => Shape::string('Absolute `http` or `https` address of the preview entry of the site, without a fragment; empty turns previews off.', 2048)->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdatePreviewSettingsInput
    {
        $reader = new Input($input);
        $url = $reader->optionalText('entryUrl', WebAddress::MAX_LENGTH);
        $reader->validate();

        if ($url !== '' && ! PreviewEntry::isValid($url)) {
            throw new ValidationFailed(['entryUrl' => 'invalid']);
        }

        return new UpdatePreviewSettingsInput($url === '' ? null : $url);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdatePreviewSettingsInput);
        $this->settings->saveEntryUrl($input->entryUrl, $context->actor->id);

        return ['entryUrl' => $input->entryUrl];
    }
}
