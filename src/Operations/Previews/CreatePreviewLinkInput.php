<?php

declare(strict_types=1);

namespace Croon\Operations\Previews;

/**
 * The record and language `previews.link` opens; null for the primary language.
 */
final readonly class CreatePreviewLinkInput
{
    public function __construct(
        public string $id,
        public ?string $locale,
    ) {}
}
