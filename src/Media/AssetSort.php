<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * Orders of the media library, written as the Content API sorts: a field,
 * ascending, or descending with a leading `-`. By upload date (newest
 * first by default), uploaded name, media type (which groups images,
 * videos, and the rest), size, or alt text in the primary language, where
 * ascending puts images without it first, then images with it, then the
 * files that need none. The names earlier versions used (`newest`,
 * `oldest`, `largest`) are still accepted.
 */
enum AssetSort: string
{
    case Newest = '-createdAt';
    case Oldest = 'createdAt';
    case Name = 'name';
    case NameDescending = '-name';
    case Type = 'type';
    case TypeDescending = '-type';
    case Smallest = 'size';
    case Largest = '-size';
    case MissingAlt = 'alt';
    case WithAlt = '-alt';

    /** Names earlier versions used, and the order each is now. */
    private const array ALIASES = ['newest' => '-createdAt', 'oldest' => 'createdAt', 'largest' => '-size'];

    public static function fromInput(string $value): ?self
    {
        return self::tryFrom(self::ALIASES[$value] ?? $value);
    }

    /**
     * Every value `fromInput` accepts, the earlier names last.
     *
     * @return non-empty-list<string>
     */
    public static function accepted(): array
    {
        return [...array_column(self::cases(), 'value'), ...array_keys(self::ALIASES)];
    }

    /**
     * The ORDER BY clause, ties broken by name and then ID so pages are
     * stable. The alt text orders read `:altKey` and `:altEmpty`, which
     * `parameters()` gives.
     */
    public function orderBy(): string
    {
        // 0: an image without alt text in the primary language; 1: one with it; 2: a file that needs none.
        $alt = "CASE WHEN kind <> 'image' THEN 2 WHEN alt LIKE :altKey AND alt NOT LIKE :altEmpty THEN 1 ELSE 0 END";

        return match ($this) {
            self::Newest => 'created_at DESC, id DESC',
            self::Oldest => 'created_at ASC, id ASC',
            self::Name => 'name ASC, id ASC',
            self::NameDescending => 'name DESC, id DESC',
            self::Type => 'mime ASC, name ASC, id ASC',
            self::TypeDescending => 'mime DESC, name ASC, id ASC',
            self::Smallest => 'size ASC, id ASC',
            self::Largest => 'size DESC, id DESC',
            self::MissingAlt => "{$alt} ASC, name ASC, id ASC",
            self::WithAlt => "{$alt} DESC, name ASC, id ASC",
        };
    }

    /**
     * What `orderBy()` reads: for the alt text orders, the stored JSON's
     * key for `$locale`, and that key with an empty text, which imported
     * files may keep (editing removes it). The JSON has no spaces and
     * escapes quotes inside texts, so the key only matches the text in
     * that language. Language codes hold no LIKE wildcards
     * (`Locales::PATTERN`).
     *
     * @return array<string, string>
     */
    public function parameters(string $locale): array
    {
        return in_array($this, [self::MissingAlt, self::WithAlt], true)
            ? ['altKey' => "%\"{$locale}\":%", 'altEmpty' => "%\"{$locale}\":\"\"%"]
            : [];
    }
}
