<?php

declare(strict_types=1);

namespace Croon\Project;

use Croon\Validation\ValidationFailed;

/**
 * The images that brand the panel: the logo, an optional logo for the dark
 * theme (the logo serves both without one), and the tab's icon, which is
 * square because the browser squeezes any other shape into a square. Each
 * one knows the smallest size that still looks sharp where it is shown.
 */
enum ProjectImage: string
{
    case Logo = 'logo';
    case LogoDark = 'logoDark';
    case Icon = 'icon';

    /** Logos are shown up to 48 px high: a smaller one is blurry. */
    public const int LOGO_MIN_HEIGHT = 32;

    /** Browsers draw tab icons at up to 32 px, twice that on sharp screens. */
    public const int ICON_MIN_SIZE = 64;

    /** How far an icon may be from square, as its longer side over its shorter one. */
    public const float ICON_MAX_RATIO = 1.25;

    /**
     * The image an operation input names in `image`; the logo when it
     * names none.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed `image` → `invalid`
     */
    public static function fromInput(array $input): self
    {
        $name = $input['image'] ?? self::Logo->value;

        return (is_string($name) ? self::tryFrom($name) : null) ?? throw new ValidationFailed(['image' => 'invalid']);
    }

    /**
     * Refuses an image too small or of the wrong shape for its place.
     *
     * @throws ValidationFailed `data` → `too_small` or `not_square`
     */
    public function check(int $width, int $height): void
    {
        if ($this !== self::Icon) {
            if ($height < self::LOGO_MIN_HEIGHT) {
                throw new ValidationFailed(['data' => 'too_small']);
            }

            return;
        }

        if (min($width, $height) < self::ICON_MIN_SIZE) {
            throw new ValidationFailed(['data' => 'too_small']);
        }

        if (max($width, $height) / min($width, $height) > self::ICON_MAX_RATIO) {
            throw new ValidationFailed(['data' => 'not_square']);
        }
    }
}
