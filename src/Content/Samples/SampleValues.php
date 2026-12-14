<?php

declare(strict_types=1);

namespace Croon\Content\Samples;

use Croon\Auth\ContentScope;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Media\Asset;
use Croon\Media\AssetKind;
use Croon\Media\AssetRepository;
use Croon\Media\SampleImages;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\MakesSamples;
use Croon\Schema\FieldTypes\SampleSource;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\Clock;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use Random\Randomizer;

/**
 * Makes up the values of sample records: for each field of a model, what
 * its type makes (`MakesSamples`), in every language of the record for a
 * translated field, with blocks filled the same way. Relations point at
 * records the installation has and the actor reads, media at sample
 * images where the field takes images (`SampleImages`, made when there
 * are not enough) and at assets of the library the field accepts
 * otherwise, so samples hang together; a field nothing can be made for
 * stays empty and is told with its reason
 * (`unfilled()`). Values come as `records.create` takes them, and go
 * through the same checks as any other.
 *
 * One instance serves one run: it remembers the records made so far, so
 * later ones link to them, and it is the source field types draw on.
 */
final class SampleValues implements SampleSource
{
    /** Records of a model that samples choose among: its latest ones. */
    private const int POOL = 50;

    /** Assets read at a time, and at most, to choose among: the library's first thousand. */
    private const int ASSET_BATCH = 100;

    private const int ASSET_POOL = 1000;

    /** @var array<string, list<string>> record IDs to point at, by model ID */
    private array $recordPool = [];

    /** @var list<Asset>|null */
    private ?array $assetPool = null;

    /** @var list<Asset>|null the library's sample assets, with those the run made */
    private ?array $samplePool = null;

    /** @var list<Asset> sample images the run made */
    private array $madeImages = [];

    /** @var array<string, true> rules and shapes a drawn image did not fit, which the run draws no more for */
    private array $misfits = [];

    /** @var array<string, mixed> the samples of the record or block being made, by field ID */
    private array $siblings = [];

    /** @var array<string, array{modelId: string, field: string, reason: string}> */
    private array $unfilled = [];

    /** Why the source had nothing to give for the field being made. */
    private ?string $reason = null;

    public function __construct(
        private readonly FieldTypes $types,
        private readonly RecordRepository $records,
        private readonly AssetRepository $assets,
        private readonly Clock $clock,
        private readonly Randomizer $random,
        private readonly Schema $schema,
        private readonly ContentScope $scope,
        private readonly ?SampleImages $images = null,
        private readonly string $actorId = '',
        private readonly NamedSamples $names = new NamedSamples(),
    ) {}

    /**
     * Sample values for a new record of `$model` written in `$locales`,
     * by field API name, a translated field's by language.
     *
     * @param  non-empty-list<string>  $locales
     * @return array<string, mixed>
     */
    public function forRecord(Model $model, array $locales): array
    {
        $shared = [];
        $translated = array_fill_keys($locales, []);
        $values = [];

        foreach ($model->fields as $field) {
            foreach ($field->localized ? $locales : [null] as $locale) {
                $this->siblings = $shared + $translated[$locale ?? $locales[0]];
                $value = $this->make($field, $model);

                if ($value === null) {
                    continue;
                }

                if ($locale === null) {
                    $shared[$field->id] = $value;
                    $values[$field->apiKey] = $value;
                } else {
                    $translated[$locale][$field->id] = $value;
                    $values[$field->apiKey] = [...(is_array($values[$field->apiKey] ?? null) ? $values[$field->apiKey] : []), $locale => $value];
                }
            }
        }

        return $values;
    }

    /**
     * Lets later samples of the run link to a record it made.
     */
    public function remember(Record $record): void
    {
        if (isset($this->recordPool[$record->modelId])) {
            $this->recordPool[$record->modelId][] = $record->id;
        }
    }

    /**
     * The sample images the run made, whose files go if what it wrote
     * does not.
     *
     * @return list<Asset>
     */
    public function madeImages(): array
    {
        return $this->madeImages;
    }

    /**
     * The fields the run left empty the last time it made each, once
     * each (a model that links to itself has nothing to point at for its
     * first record only, which is not worth telling): `no_records` for a
     * relation whose models have no records, `no_assets` for a media
     * field no asset of the library fits, `no_sample` for a field
     * nothing could be made for, such as one with a `pattern`.
     *
     * @return list<array{modelId: string, field: string, reason: string}>
     */
    public function unfilled(): array
    {
        return array_values($this->unfilled);
    }

    public function integer(int $min, int $max): int
    {
        return $this->random->getInt($min, max($min, $max));
    }

    public function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    public function words(int $min, int $max): string
    {
        $words = [];

        for ($count = $this->integer(max(1, $min), $max); $count > 0; $count--) {
            $words[] = $this->pick(SampleWords::ALL);
        }

        return implode(' ', $words);
    }

    public function sentence(): string
    {
        return ucfirst($this->words(6, 12)) . '.';
    }

    public function paragraph(): string
    {
        $sentences = [];

        for ($count = $this->integer(3, 5); $count > 0; $count--) {
            $sentences[] = $this->sentence();
        }

        return implode(' ', $sentences);
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function records(array $modelIds, int $count): array
    {
        $pool = [];

        foreach ($modelIds as $modelId) {
            if ($this->scope->reads($modelId)) {
                $this->recordPool[$modelId] ??= array_map(
                    static fn(Record $record): string => $record->id,
                    $this->records->latest($modelId, self::POOL, 0),
                );
                $pool = [...$pool, ...$this->recordPool[$modelId]];
            }
        }

        if ($pool === []) {
            $this->reason = 'no_records';

            return [];
        }

        return array_slice($this->random->shuffleArray($pool), 0, max(1, $count));
    }

    public function assets(AssetRules $rules, int $count, ?string $aspectRatio = null): array
    {
        $fitting = $this->sampleImages($rules, $aspectRatio);

        if ($fitting === []) {
            $this->assetPool ??= $this->libraryAssets();
            $fitting = array_values(array_filter($this->assetPool, static fn(Asset $asset): bool => $rules->check($asset) === null));
        }

        if ($fitting === []) {
            $this->reason = 'no_assets';

            return [];
        }

        return array_map(
            static fn(Asset $asset): string => $asset->id,
            array_slice($this->random->shuffleArray($fitting), 0, max(1, $count)),
        );
    }

    /**
     * The sample images that fit `$rules` and, when given, have the shape
     * `$ratio`: the library's, and up to `SampleImages::PER_SHAPE` made
     * when it has fewer. None for rules that take no images, or a
     * minimum size a drawn picture may not reach; those choose among
     * the whole library.
     *
     * @return list<Asset>
     */
    private function sampleImages(AssetRules $rules, ?string $ratio): array
    {
        if ($this->images === null || ! $this->images->available() || ! in_array(AssetKind::Image, $rules->kinds, true) || $rules->minSize !== null) {
            return [];
        }

        $key = serialize([$rules, $ratio]);
        $this->samplePool ??= $this->assets->samples(self::ASSET_POOL);
        $fits = static fn(Asset $asset): bool => $rules->check($asset) === null && ($ratio === null || SampleImages::hasRatio($asset, $ratio));
        $fitting = array_values(array_filter($this->samplePool, $fits));

        for ($variant = count($fitting); $variant < SampleImages::PER_SHAPE && ! isset($this->misfits[$key]); $variant++) {
            try {
                $image = $this->images->make($ratio ?? SampleImages::DEFAULT_RATIO, $variant, $this->actorId);
            } catch (ValidationFailed) {
                // The project's upload limit does not take it: the library is chosen from instead.
                break;
            }

            $this->madeImages[] = $image;
            $this->samplePool[] = $image;

            // One that does not fit (a field's `maxSize` below it) would not fit drawn again.
            if ($fits($image)) {
                $fitting[] = $image;
            } else {
                $this->misfits[$key] = true;
            }
        }

        return $fitting;
    }

    /**
     * The assets samples choose among, read a batch at a time.
     *
     * @return list<Asset>
     */
    private function libraryAssets(): array
    {
        $assets = [];

        do {
            $batch = $this->assets->batch($assets === [] ? null : $assets[count($assets) - 1]->id, self::ASSET_BATCH);
            $assets = [...$assets, ...$batch];
        } while (count($batch) === self::ASSET_BATCH && count($assets) < self::ASSET_POOL);

        return $assets;
    }

    public function block(string $modelId): ?array
    {
        $model = $this->schema->model($modelId);

        if ($model === null) {
            return null;
        }

        $outer = $this->siblings;
        $this->siblings = [];
        $values = [];

        foreach ($model->fields as $field) {
            $value = $this->make($field, $model);

            if ($value !== null) {
                $this->siblings[$field->id] = $value;
                $values[$field->apiKey] = $value;
            }
        }

        $this->siblings = $outer;

        return ['type' => $model->id, 'values' => $values];
    }

    public function sibling(string $fieldId): mixed
    {
        return $this->siblings[$fieldId] ?? null;
    }

    /**
     * A sample for one field, in the language being written: one of its
     * allowed values when it lists them, else one that fits its name
     * (`NamedSamples`) when the field takes it, else what its type makes.
     * A value the field would refuse counts as none.
     */
    private function make(Field $field, Model $model): mixed
    {
        $type = $this->types->find($field->type);
        $allowed = $field->validations['values'] ?? null;
        $this->reason = null;
        $value = match (true) {
            $type === null => null,
            is_array($allowed) && $allowed !== [] => $this->pick(array_values($allowed)),
            $type instanceof MakesSamples => $this->named($field, $type, $model) ?? $type->sample($field, $this),
            default => null,
        };

        $key = "{$model->id}.{$field->id}";

        if ($type === null || $value === null || ! $this->fits($field, $type, $value)) {
            $this->unfilled[$key] = ['modelId' => $model->id, 'field' => $field->apiKey, 'reason' => $this->reason ?? 'no_sample'];

            return null;
        }

        unset($this->unfilled[$key]);

        return $value;
    }

    /**
     * The sample that fits the field's name, or null when there is none,
     * the field would refuse it, or a unique slug is made from it: a
     * short list of cities would run out of slugs.
     */
    private function named(Field $field, FieldType $type, Model $model): mixed
    {
        foreach ($model->fields as $other) {
            if ($other->type === 'slug' && ($other->settings['source'] ?? null) === $field->id && $other->hasValidation('unique')) {
                return null;
            }
        }

        $value = $this->names->value($field, $this);

        return $value !== null && $this->fits($field, $type, $value) ? $value : null;
    }

    private function fits(Field $field, FieldType $type, mixed $value): bool
    {
        if ($type->validate($value, $field->settings) !== null) {
            return false;
        }

        foreach ($field->validations as $name => $config) {
            if ($this->types->validations()->find($name)?->check($value, $config) !== null) {
                return false;
            }
        }

        return true;
    }
}
