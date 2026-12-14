<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use JsonSerializable;

/**
 * A type a field can be converted to, with the settings that fix what its
 * values are (a long text's format, whether a number is whole, whether a
 * date has a time). Other settings, such as a choice's options, are chosen
 * with the conversion.
 */
final readonly class ConversionTarget implements JsonSerializable
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public string $type,
        public array $settings = [],
    ) {}

    /**
     * Whether a field of `$type` with these normalized settings is this target.
     *
     * @param  array<string, mixed>  $settings
     */
    public function matches(string $type, array $settings): bool
    {
        if ($type !== $this->type) {
            return false;
        }

        foreach ($this->settings as $key => $value) {
            if (($settings[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{type: string, settings: object}
     */
    public function jsonSerialize(): array
    {
        return ['type' => $this->type, 'settings' => (object) $this->settings];
    }
}
