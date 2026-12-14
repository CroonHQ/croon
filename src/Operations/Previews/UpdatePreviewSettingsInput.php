<?php

declare(strict_types=1);

namespace Croon\Operations\Previews;

/**
 * The preview entry address `previews.settings.update` sets, or null to turn previews off.
 */
final readonly class UpdatePreviewSettingsInput
{
    public function __construct(public ?string $entryUrl) {}
}
