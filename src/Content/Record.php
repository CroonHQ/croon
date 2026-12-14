<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\CanonicalJson;
use Croon\Schema\Schema;
use Croon\Support\Timestamp;
use UnexpectedValueException;

/**
 * One content record. Values are keyed by field ID, never by API name, so
 * renaming a field never touches stored content; translated fields hold a
 * value per language (`{"ca": "Hola", "en": "Hello"}`). Each version also
 * stores the record's languages: null when it follows every language of
 * the project, or a list of codes (see `RecordLocales`). Its `position`
 * places it in its model's manual order (see `RecordRepository::move()`),
 * the same for both versions and every language. A `sample` record is
 * content made in development to try a site with (see
 * `Croon\Content\Samples\SampleValues`), so all of them can be removed
 * together; it stays one until someone saves it outside development (see
 * `RecordRepository::saveDraft()`) or keeps it as real content (see
 * `RecordRepository::keep()`). `sampleEdited` tells that someone other than who made a sample has changed it since, so removing it
 * would take their work; only a sample has it.
 * `publishedUpdatedAt` is when the published version last changed
 * (published, or rewritten), null without one, and never when a draft was
 * saved, which `updatedAt` tells. `version` grows each time the draft
 * changes (its values or languages), so a save can tell that it was made
 * from an older draft (see `RecordRepository::saveDraft()`).
 */
final readonly class Record
{
    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $published
     * @param  list<string>|null  $draftLocales
     * @param  list<string>|null  $publishedLocales
     */
    public function __construct(
        public string $id,
        public string $modelId,
        public array $draft,
        public ?array $published,
        public string $createdAt,
        public string $updatedAt,
        public ?string $publishedAt,
        public ?array $draftLocales = null,
        public ?array $publishedLocales = null,
        public ?string $createdBy = null,
        public ?string $updatedBy = null,
        public ?string $firstPublishedAt = null,
        public int $position = 0,
        public bool $sample = false,
        public bool $sampleEdited = false,
        public ?string $publishedUpdatedAt = null,
        public int $version = 1,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Record row has no "%s".', $column));
        $published = is_string($row['published'] ?? null) ? self::decode($row['published']) : null;

        return new self(
            id: $text('id'),
            modelId: $text('model_id'),
            draft: self::decode($text('draft')),
            published: $published,
            createdAt: $text('created_at'),
            updatedAt: $text('updated_at'),
            publishedAt: is_string($row['published_at'] ?? null) ? $row['published_at'] : null,
            draftLocales: self::decodeLocales($row['draft_locales'] ?? null),
            publishedLocales: self::decodeLocales($row['published_locales'] ?? null),
            createdBy: is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
            updatedBy: is_string($row['updated_by'] ?? null) ? $row['updated_by'] : null,
            firstPublishedAt: is_string($row['first_published_at'] ?? null) ? $row['first_published_at'] : null,
            position: is_numeric($row['position'] ?? null) ? (int) $row['position'] : 0,
            sample: is_numeric($row['sample'] ?? null) && (int) $row['sample'] === 1,
            sampleEdited: is_numeric($row['sample_edited'] ?? null) && (int) $row['sample_edited'] === 1,
            publishedUpdatedAt: is_string($row['published_updated_at'] ?? null) ? $row['published_updated_at'] : null,
            version: is_numeric($row['version'] ?? null) ? (int) $row['version'] : 1,
        );
    }

    /**
     * Languages are compared as `$schema` reads them, so a language removed
     * from the project does not make a published record look changed.
     */
    public function status(Schema $schema): RecordStatus
    {
        return match (true) {
            $this->published === null => RecordStatus::Draft,
            self::sameValues($this->published, $this->draft)
                && RecordLocales::resolve($this->publishedLocales, $schema) === RecordLocales::resolve($this->draftLocales, $schema) => RecordStatus::Published,
            default => RecordStatus::Changed,
        };
    }

    /**
     * Whether the draft just written waits to go on the site: not published,
     * or changed since (see `status()`). Stored with the record (`pending`)
     * so lists and counts read it without comparing versions; unpublishing
     * stores that it does not (`RecordRepository::unpublish()`).
     */
    public function pending(Schema $schema): bool
    {
        return $this->status($schema) !== RecordStatus::Published;
    }

    /**
     * Whether two versions hold the same values, whatever order their
     * fields were stored in.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function sameValues(array $a, array $b): bool
    {
        return self::sorted($a) === self::sorted($b);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function values(Version $version): ?array
    {
        return $version === Version::Draft ? $this->draft : $this->published;
    }

    /**
     * The languages stored with a version: null when the record follows
     * every language, or when the version does not exist.
     *
     * @return list<string>|null
     */
    public function locales(Version $version): ?array
    {
        return $version === Version::Draft ? $this->draftLocales : $this->publishedLocales;
    }

    /**
     * Languages as stored in a column, or null when it holds none.
     *
     * @param  list<string>|null  $locales
     */
    public static function encodeLocales(?array $locales): ?string
    {
        return $locales === null ? null : CanonicalJson::encode($locales);
    }

    /**
     * Dates for sites reading `$version`, in ISO 8601 UTC. `updatedAt` is
     * when that version last changed; `publishedAt` is the latest
     * publication; `firstPublishedAt` the first, null for records published
     * before it was stored.
     *
     * @return array{createdAt: string, updatedAt: string, publishedAt: string|null, firstPublishedAt: string|null}
     */
    public function dates(Version $version): array
    {
        $updatedAt = $version === Version::Published ? $this->publishedUpdatedAt ?? $this->publishedAt : null;

        return [
            'createdAt' => self::iso($this->createdAt),
            'updatedAt' => self::iso($updatedAt ?? $this->updatedAt),
            'publishedAt' => $this->publishedAt === null ? null : self::iso($this->publishedAt),
            'firstPublishedAt' => $this->firstPublishedAt === null ? null : self::iso($this->firstPublishedAt),
        ];
    }

    private static function iso(string $stored): string
    {
        return Timestamp::parse($stored)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Canonical JSON with keys sorted at every depth, so a version saved
     * after fields or languages were reordered still equals one with the
     * same values. Lists keep their order, which is part of the value.
     *
     * @param  array<mixed>  $values
     */
    private static function sorted(array $values): string
    {
        return CanonicalJson::encode(self::ordered($values));
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function ordered(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(static fn(mixed $value): mixed => is_array($value) ? self::ordered($value) : $value, $values);
    }

    /**
     * Languages as stored in a column (a JSON list), or null when it holds none.
     *
     * @return list<string>|null
     */
    public static function decodeLocales(mixed $json): ?array
    {
        $decoded = is_string($json) ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : null;
        $locales = is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];

        return $locales === [] ? null : $locales;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        // More room than any request can write (JsonBody::MAXIMUM_DEPTH), so a
        // stored record always reads back.
        $values = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($values) ? array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
