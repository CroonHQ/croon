<?php

declare(strict_types=1);

namespace Croon\Project;

/**
 * One of the project's uploaded images, a logo or its icon (see
 * `ProjectImage`): its file in `storage/project/` (a random name, which
 * also versions its URL) and its size in pixels.
 */
final readonly class Logo
{
    /** File name pattern: 32 random hexadecimal digits and the image's extension. */
    public const string FILE_PATTERN = '[0-9a-f]{32}\.(?:png|jpg|webp)';

    public function __construct(
        public string $file,
        public int $width,
        public int $height,
    ) {}

    /**
     * Reads a stored logo; null when the value is not one.
     */
    public static function fromStored(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $file = $data['file'] ?? null;
        $width = $data['width'] ?? null;
        $height = $data['height'] ?? null;

        if (! is_string($file) || preg_match('/^' . self::FILE_PATTERN . '$/D', $file) !== 1 || ! is_int($width) || ! is_int($height)) {
            return null;
        }

        return new self($file, $width, $height);
    }

    /** The media type it is served with, from its extension. */
    public function mediaType(): string
    {
        return LogoFiles::TYPES[pathinfo($this->file, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
    }

    /**
     * @return array{file: string, width: int, height: int}
     */
    public function toArray(): array
    {
        return ['file' => $this->file, 'width' => $this->width, 'height' => $this->height];
    }
}
