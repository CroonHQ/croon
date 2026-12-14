<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\SampleSource;
use DateTimeImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A source of samples that repeats itself: seeded chance, a fixed time,
 * and the records, assets, and blocks a test gives it.
 */
final class FakeSampleSource implements SampleSource
{
    private Randomizer $random;

    /** @var list<string|null> the shape each call for assets asked for */
    public array $aspectRatios = [];

    /**
     * @param  list<string>  $records
     * @param  list<string>  $assets
     * @param  array<string, mixed>  $siblings  by field ID
     */
    public function __construct(
        int $seed = 1,
        private readonly array $records = [],
        private readonly array $assets = [],
        private readonly array $siblings = [],
    ) {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function integer(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    public function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    public function words(int $min, int $max): string
    {
        return implode(' ', array_fill(0, $this->integer($min, $max), 'lorem'));
    }

    public function sentence(): string
    {
        return 'Lorem ipsum dolor sit amet.';
    }

    public function paragraph(): string
    {
        return 'Lorem ipsum dolor sit amet. Consectetur adipiscing elit.';
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-22 10:00:00 UTC');
    }

    public function records(array $modelIds, int $count): array
    {
        return array_slice($this->records, 0, $count);
    }

    public function assets(AssetRules $rules, int $count, ?string $aspectRatio = null): array
    {
        $this->aspectRatios[] = $aspectRatio;

        return array_slice($this->assets, 0, $count);
    }

    public function block(string $modelId): array
    {
        return ['type' => $modelId, 'values' => ['text' => 'Lorem']];
    }

    public function sibling(string $fieldId): mixed
    {
        return $this->siblings[$fieldId] ?? null;
    }
}
