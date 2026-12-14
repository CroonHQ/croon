<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Content\Record;
use Croon\Schema\Ids;
use Croon\Schema\Locales;
use Croon\Schema\Seeders\Seeder;
use Croon\Support\Timestamp;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A record as a content package carries it, one JSON line in
 * `content/records/{model apiKey}.jsonl`: the shape of a production
 * seeder (its UUID, model ID, place in the manual order, and values keyed
 * by field ID as stored) with both versions, each with its languages
 * (null for every language), its dates in ISO 8601 UTC, and who created
 * and last changed it, by their IDs, `sample: true` for a sample record,
 * and `sampleEdited: true` for a sample someone other than who made it has
 * changed since (both left out otherwise). Importing it replaces the
 * record with the same UUID, whole.
 */
final readonly class PackageRecord
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(Record $record): array
    {
        return [
            'id' => $record->id,
            'modelId' => $record->modelId,
            'position' => $record->position,
            'draft' => ['locales' => $record->draftLocales, 'values' => (object) $record->draft],
            'published' => $record->published === null ? null : ['locales' => $record->publishedLocales, 'values' => (object) $record->published],
            'createdAt' => self::iso($record->createdAt),
            'updatedAt' => self::iso($record->updatedAt),
            'publishedAt' => $record->publishedAt === null ? null : self::iso($record->publishedAt),
            'firstPublishedAt' => $record->firstPublishedAt === null ? null : self::iso($record->firstPublishedAt),
            ...($record->publishedUpdatedAt === null ? [] : ['publishedUpdatedAt' => self::iso($record->publishedUpdatedAt)]),
            'createdBy' => $record->createdBy,
            'updatedBy' => $record->updatedBy,
            ...($record->sample ? ['sample' => true] : []),
            ...($record->sample && $record->sampleEdited ? ['sampleEdited' => true] : []),
        ];
    }

    /**
     * Reads one line, or null when it is not a record this format writes.
     */
    public static function read(mixed $data): ?Record
    {
        if (! is_array($data)) {
            return null;
        }

        $id = $data['id'] ?? null;
        $modelId = $data['modelId'] ?? null;
        $position = $data['position'] ?? null;
        $draft = self::version($data['draft'] ?? null);
        $published = ($data['published'] ?? null) === null ? null : self::version($data['published']);
        [$createdAt, $updatedAt] = [self::stored($data['createdAt'] ?? null), self::stored($data['updatedAt'] ?? null)];
        [$publishedAt, $firstPublishedAt] = [self::stored($data['publishedAt'] ?? null), self::stored($data['firstPublishedAt'] ?? null)];

        if (! is_string($id) || preg_match(Seeder::UUID_PATTERN, $id) !== 1 || ! is_string($modelId) || preg_match(Ids::MODEL_PATTERN, $modelId) !== 1
            || ! is_int($position) || $draft === null || (($data['published'] ?? null) !== null && $published === null) || $createdAt === null || $updatedAt === null) {
            return null;
        }

        $actor = static fn(mixed $value): ?string => is_string($value) && strlen($value) <= 36 ? $value : null;

        return new Record(
            $id,
            $modelId,
            $draft['values'],
            $published['values'] ?? null,
            $createdAt,
            $updatedAt,
            $published === null ? null : $publishedAt ?? $updatedAt,
            $draft['locales'],
            $published['locales'] ?? null,
            $actor($data['createdBy'] ?? null),
            $actor($data['updatedBy'] ?? null),
            $firstPublishedAt,
            $position,
            ($data['sample'] ?? false) === true,
            ($data['sample'] ?? false) === true && ($data['sampleEdited'] ?? false) === true,
            $published === null ? null : self::stored($data['publishedUpdatedAt'] ?? null),
        );
    }

    /**
     * @return array{values: array<string, mixed>, locales: list<string>|null}|null
     */
    private static function version(mixed $data): ?array
    {
        if (! is_array($data) || ! is_array($data['values'] ?? null) || ($data['values'] !== [] && array_is_list($data['values']))) {
            return null;
        }

        $locales = $data['locales'] ?? null;

        if ($locales !== null && (! is_array($locales) || ! array_is_list($locales) || array_filter($locales, static fn(mixed $code): bool => ! is_string($code) || preg_match(Locales::PATTERN, $code) !== 1) !== [])) {
            return null;
        }

        $values = [];

        foreach ($data['values'] as $key => $value) {
            if (is_string($key) && preg_match(Ids::FIELD_PATTERN, $key) === 1) {
                $values[$key] = $value;
            }
        }

        return ['values' => $values, 'locales' => $locales === null || $locales === [] ? null : array_values(array_filter($locales, is_string(...)))];
    }

    private static function iso(string $stored): string
    {
        return Timestamp::parse($stored)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * An ISO 8601 UTC date as the database stores it, or null.
     */
    private static function stored(mixed $value): ?string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC')) : false;

        return $date === false ? null : Timestamp::format($date);
    }
}
