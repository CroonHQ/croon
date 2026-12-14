<?php

declare(strict_types=1);

namespace Croon\Seo;

/**
 * The value of an SEO field in one language: what a record's page says to
 * search engines and to sites that share it. Every part is optional:
 * `title` and `description` (single lines, up to 300 and 1,000
 * characters; the field's soft limits are for editors only), `image` (an
 * image asset's ID), `noIndex` (keep the page out of search results),
 * `canonical` (an absolute http or https address), and `twitterCard`
 * (`summary` or `summary_large_image`). Stored in this order, without the
 * parts left empty; a value with none is no value.
 */
final readonly class SeoValue
{
    public const int TITLE_MAX_LENGTH = 300;

    public const int DESCRIPTION_MAX_LENGTH = 1000;

    public const array TWITTER_CARDS = ['summary', 'summary_large_image'];

    private const array KEYS = ['title', 'description', 'image', 'noIndex', 'canonical', 'twitterCard'];

    private const string ASSET_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    public function __construct(
        public ?string $title = null,
        public ?string $description = null,
        public ?string $image = null,
        public bool $noIndex = false,
        public ?string $canonical = null,
        public ?string $twitterCard = null,
    ) {}

    /**
     * Why a value sent for the field is refused (`invalid`, or `too_long`
     * for a title or description over its hard limit), or null when it is
     * accepted.
     */
    public static function check(mixed $value): ?string
    {
        if (! is_array($value) || array_is_list($value) || array_diff(array_keys($value), self::KEYS) !== []) {
            return 'invalid';
        }

        $title = $value['title'] ?? null;
        $description = $value['description'] ?? null;
        $image = $value['image'] ?? null;
        $canonical = $value['canonical'] ?? null;
        $card = $value['twitterCard'] ?? null;

        return match (true) {
            ($title !== null && ! is_string($title)) || ($description !== null && ! is_string($description)) => 'invalid',
            $image !== null && (! is_string($image) || preg_match(self::ASSET_ID, $image) !== 1) => 'invalid',
            ! is_bool($value['noIndex'] ?? false) => 'invalid',
            $canonical !== null && $canonical !== '' && ! WebAddress::isValid($canonical) => 'invalid',
            $card !== null && ! in_array($card, self::TWITTER_CARDS, true) => 'invalid',
            mb_strlen(self::line($title)) > self::TITLE_MAX_LENGTH, mb_strlen(self::line($description)) > self::DESCRIPTION_MAX_LENGTH => 'too_long',
            default => null,
        };
    }

    /**
     * A stored or accepted value, read leniently: parts that are not what
     * they should be are left out.
     */
    public static function from(mixed $value): self
    {
        $value = is_array($value) ? $value : [];
        $image = $value['image'] ?? null;
        $canonical = $value['canonical'] ?? null;
        $card = $value['twitterCard'] ?? null;

        return new self(
            self::optionalLine($value['title'] ?? null),
            self::optionalLine($value['description'] ?? null),
            is_string($image) && preg_match(self::ASSET_ID, $image) === 1 ? $image : null,
            ($value['noIndex'] ?? false) === true,
            WebAddress::isValid($canonical) && is_string($canonical) ? $canonical : null,
            is_string($card) && in_array($card, self::TWITTER_CARDS, true) ? $card : null,
        );
    }

    /**
     * As it is stored: the parts that are set, in canonical order; null
     * when none is.
     *
     * @return array<string, string|true>|null
     */
    public function toStored(): ?array
    {
        $stored = array_filter([
            'title' => $this->title,
            'description' => $this->description,
            'image' => $this->image,
            'noIndex' => $this->noIndex ? true : null,
            'canonical' => $this->canonical,
            'twitterCard' => $this->twitterCard,
        ], static fn(string|bool|null $part): bool => $part !== null);

        return $stored === [] ? null : $stored;
    }

    /**
     * Text on one line: line breaks become spaces, and the text is
     * trimmed.
     */
    private static function line(mixed $text): string
    {
        return is_string($text) ? trim((string) preg_replace('/\s*\R\s*/u', ' ', $text)) : '';
    }

    private static function optionalLine(mixed $text): ?string
    {
        $line = self::line($text);

        return $line === '' ? null : $line;
    }
}
