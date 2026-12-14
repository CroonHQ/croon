<?php

declare(strict_types=1);

namespace Croon\Seo;

/**
 * The project's SEO defaults in one content language: the site's name, a
 * suffix added to page titles (` · Northwind`), and the title,
 * description, and sharing image of pages that do not set their own.
 * Every part is optional.
 */
final readonly class SeoLocaleDefaults
{
    public const int SITE_NAME_MAX_LENGTH = 100;

    public const int TITLE_SUFFIX_MAX_LENGTH = 60;

    public function __construct(
        public ?string $siteName = null,
        public ?string $titleSuffix = null,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $image = null,
    ) {}

    /**
     * Stored defaults, read leniently: what is not text is left out.
     */
    public static function fromStored(mixed $data): self
    {
        $data = is_array($data) ? $data : [];
        $text = static fn(string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self($text('siteName'), $text('titleSuffix'), $text('title'), $text('description'), $text('image'));
    }

    /**
     * Each part left empty here taken from `$fallback` (the primary
     * language's defaults).
     */
    public function orElse(self $fallback): self
    {
        return new self(
            $this->siteName ?? $fallback->siteName,
            $this->titleSuffix ?? $fallback->titleSuffix,
            $this->title ?? $fallback->title,
            $this->description ?? $fallback->description,
            $this->image ?? $fallback->image,
        );
    }

    public function isEmpty(): bool
    {
        return $this->toArray() === [];
    }

    /**
     * The parts that are set, in order.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return array_filter([
            'siteName' => $this->siteName,
            'titleSuffix' => $this->titleSuffix,
            'title' => $this->title,
            'description' => $this->description,
            'image' => $this->image,
        ], is_string(...));
    }
}
