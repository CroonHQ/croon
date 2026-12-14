<?php

declare(strict_types=1);

namespace Acme\Icons;

use Croon\Extension\ExtensionSettings;

/** The settings of the icon set: how large the panel shows icons. */
final readonly class IconSettings
{
    public const int DEFAULT_SIZE = 32;

    public const int MIN_SIZE = 16;

    public const int MAX_SIZE = 96;

    public function __construct(public int $previewSize) {}

    /**
     * The settings as stored, or their defaults.
     *
     * @return array{previewSize: int}
     */
    public static function read(ExtensionSettings $settings): array
    {
        $size = $settings->get('previewSize');

        return ['previewSize' => is_int($size) ? $size : self::DEFAULT_SIZE];
    }
}
