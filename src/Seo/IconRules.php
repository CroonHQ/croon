<?php

declare(strict_types=1);

namespace Croon\Seo;

use Croon\Media\SvgSanitizer;

/**
 * What the site's icons must be, shared by the SEO defaults, which check
 * an asset when it is chosen, and by `assets.replace`, which keeps an asset
 * in use as an icon fit for it. Each rule answers an error code, or null
 * when the file fits: `unsupported_type` for a type the icon cannot be,
 * `not_square`, and `too_small`. An SVG whose size cannot be read is
 * accepted, since it scales.
 *
 * - favicon: a PNG, or an SVG that is square;
 * - iPhone icon (`appleTouchIcon`): a PNG that is square and at least
 *   `APPLE_TOUCH_ICON_MIN` pixels wide.
 */
final readonly class IconRules
{
    public const int APPLE_TOUCH_ICON_MIN = 180;

    public static function favicon(string $mime, ?int $width, ?int $height): ?string
    {
        return match (true) {
            $mime === 'image/png' => null,
            $mime === SvgSanitizer::MIME => self::isSquare($width, $height) ? null : 'not_square',
            default => 'unsupported_type',
        };
    }

    public static function appleTouchIcon(string $mime, ?int $width, ?int $height): ?string
    {
        return match (true) {
            $mime !== 'image/png' => 'unsupported_type',
            ! self::isSquare($width, $height) => 'not_square',
            ($width ?? 0) < self::APPLE_TOUCH_ICON_MIN => 'too_small',
            default => null,
        };
    }

    /**
     * The rule for an asset used in the given places of the defaults
     * (`favicon`, `appleTouchIcon`, or others, which add none), or null
     * when none applies.
     *
     * @param  list<string>  $places
     * @return (callable(string, ?int, ?int): ?string)|null
     */
    public static function forPlaces(array $places): ?callable
    {
        $rules = array_values(array_filter([
            in_array('favicon', $places, true) ? self::favicon(...) : null,
            in_array('appleTouchIcon', $places, true) ? self::appleTouchIcon(...) : null,
        ]));

        if ($rules === []) {
            return null;
        }

        return static function (string $mime, ?int $width, ?int $height) use ($rules): ?string {
            foreach ($rules as $rule) {
                $error = $rule($mime, $width, $height);

                if ($error !== null) {
                    return $error;
                }
            }

            return null;
        };
    }

    /**
     * An SVG without a readable size has none to compare, so it passes.
     */
    private static function isSquare(?int $width, ?int $height): bool
    {
        return $width === null || $height === null || $width === $height;
    }
}
