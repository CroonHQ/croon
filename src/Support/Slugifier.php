<?php

declare(strict_types=1);

namespace Croon\Support;

/**
 * Makes a slug from text, as the panel does: lowercase ASCII letters and
 * digits joined by single hyphens, at most 255 characters (`Hello, Món!`
 * becomes `hello-mon`). Case and accents go first (`TextFold`). The rules
 * are the panel's (`editors/slugify.ts`), so a slug made while converting a
 * field equals the one the panel would make.
 */
final readonly class Slugifier
{
    public const int MAXIMUM_LENGTH = 255;

    private TextFold $fold;

    /**
     * @param  bool|null  $normalizer  whether to use `Normalizer`; by default, when it exists
     */
    public function __construct(?bool $normalizer = null)
    {
        $this->fold = new TextFold($normalizer);
    }

    public function slug(string $text): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $this->fold->fold($text)), '-');

        return rtrim(substr($slug, 0, self::MAXIMUM_LENGTH), '-');
    }
}
