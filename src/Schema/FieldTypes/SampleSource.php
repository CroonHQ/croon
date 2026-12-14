<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use DateTimeImmutable;

/**
 * What a field type draws on to make a sample value (`MakesSamples`):
 * chance, made-up text, the time, and what the installation already has
 * to point at. A type never reads the database or the clock itself, so
 * samples can be repeated in tests.
 */
interface SampleSource
{
    /**
     * A whole number from `$min` to `$max`, both included.
     */
    public function integer(int $min, int $max): int;

    /**
     * One of `$items`.
     *
     * @template T
     *
     * @param  non-empty-list<T>  $items
     * @return T
     */
    public function pick(array $items): mixed;

    /**
     * From `$min` to `$max` lowercase words separated by spaces.
     */
    public function words(int $min, int $max): string;

    /**
     * A sentence: capitalized, with its full stop.
     */
    public function sentence(): string;

    /**
     * A paragraph of a few sentences, on one line.
     */
    public function paragraph(): string;

    public function now(): DateTimeImmutable;

    /**
     * IDs of up to `$count` distinct records of these models, at random;
     * fewer, or none, when they do not have as many.
     *
     * @param  list<string>  $modelIds
     * @return list<string>
     */
    public function records(array $modelIds, int $count): array;

    /**
     * IDs of up to `$count` distinct assets of the media library that
     * follow `$rules`, at random; fewer, or none, when it does not have
     * as many. Where the rules take images, they are sample images, of
     * the shape `$aspectRatio` (`16:9`) when given, made when there are
     * not enough.
     *
     * @return list<string>
     */
    public function assets(AssetRules $rules, int $count, ?string $aspectRatio = null): array;

    /**
     * A block of a block model with sample values, as writes take it
     * (`{type, values}`), or null when the model does not exist.
     *
     * @return array{type: string, values: array<string, mixed>}|null
     */
    public function block(string $modelId): ?array;

    /**
     * The sample already made for another field of the same record or
     * block, in the language being written, or null when it has none: a
     * slug is made from its source text.
     */
    public function sibling(string $fieldId): mixed;
}
