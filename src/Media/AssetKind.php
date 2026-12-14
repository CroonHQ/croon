<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * What an asset is, as fields allow it and the library filters it: an
 * image (processed into derived sizes, but SVG), a video, an audio file,
 * a document, archive, or caption file, or a file of any other type, only
 * ever offered as a download.
 */
enum AssetKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case File = 'file';

    /**
     * @return non-empty-list<string>
     */
    public static function names(): array
    {
        return array_map(static fn(self $kind): string => $kind->value, self::cases());
    }
}
