<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\Ids;
use Croon\Schema\ModelKind;

/**
 * Modular content (`blocks`): an ordered list of block instances, each
 * `{id, type, values}` (see `BlockInstance`), of the block models named in
 * `models`. Optional `min` and `max` bound how many a value holds, and
 * `single` limits it to one block that sites read as an object, and that
 * is written either as that object or as a list of one. The values
 * inside each block are checked against its model by the content
 * layer; they are stored inside the record, are not indexed for filtering,
 * and never unique. The records and assets they link to are indexed under
 * the field, so links and asset usage find them.
 */
final readonly class BlocksType implements FieldType, ContainsBlocks, ServesList, TypedForSites, MakesSamples
{
    /** The largest `min` or `max`. */
    private const int MAXIMUM_COUNT = 1000;

    /** The largest value, encoded as JSON, so a record stays small enough to read at once. */
    public const int MAXIMUM_BYTES = 1_000_000;

    public function name(): string
    {
        return 'blocks';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return $names->blocks($this->blockModels($settings));
    }

    /**
     * One to three blocks of the field's models, within `min` and `max`.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $models = $this->blockModels($field->settings);

        if ($models === []) {
            return null;
        }

        $min = is_int($field->settings['min'] ?? null) ? $field->settings['min'] : 1;
        $max = max($min, min(is_int($field->settings['max'] ?? null) ? $field->settings['max'] : 3, 3));
        $blocks = [];

        for ($count = $source->integer($min, $max); $count > 0; $count--) {
            $blocks[] = $source->block($source->pick($models));
        }

        $blocks = array_values(array_filter($blocks));

        return $blocks === [] ? null : $blocks;
    }

    public function servesList(array $settings): bool
    {
        return ($settings['single'] ?? false) !== true;
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $models = $reader->stringList('models', Ids::MODEL_PATTERN);
        $bounds = [];

        foreach (['min', 'max'] as $key) {
            $bound = $settings[$key] ?? null;

            if ($bound !== null && (! is_int($bound) || $bound < 1 || $bound > self::MAXIMUM_COUNT)) {
                $reader->fail($key, 'invalid');
            } elseif ($bound !== null) {
                $bounds[$key] = $bound;
            }
        }

        if (isset($bounds['min'], $bounds['max']) && $bounds['min'] > $bounds['max']) {
            $reader->fail('max', 'invalid');
        }

        $single = $settings['single'] ?? false;

        if (! is_bool($single)) {
            $reader->fail('single', 'invalid');
        } elseif ($single && (($bounds['min'] ?? 1) !== 1 || ($bounds['max'] ?? 1) !== 1)) {
            $reader->fail('max', 'invalid');
        }

        $reader->validate(['models', 'min', 'max', 'single']);

        return $single === true
            ? ['models' => $models, ...$bounds, 'max' => 1, 'single' => true]
            : ['models' => $models, ...$bounds];
    }

    /**
     * A list of block instances (`invalid` otherwise), or one instance in a
     * `single` field, with distinct IDs (`duplicate_block`), at most
     * `MAXIMUM_BYTES` of JSON (`too_long`), and as many as `min` and `max`
     * allow (`too_few`, `too_many`). Whether the field accepts each block's
     * model is checked with its place.
     */
    public function validate(mixed $value, array $settings): ?string
    {
        $value = self::asList($value, $settings);

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, static fn(mixed $item): bool => ! BlockInstance::fits($item)) !== []) {
            return 'invalid';
        }

        $min = $settings['min'] ?? null;
        $max = $settings['max'] ?? null;

        return match (true) {
            strlen((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > self::MAXIMUM_BYTES => 'too_long',
            ! BlockInstance::distinctIds($value) => 'duplicate_block',
            is_int($min) && count($value) < $min => 'too_few',
            is_int($max) && count($value) > $max => 'too_many',
            default => null,
        };
    }

    /**
     * A list of instances, each with its keys in order and an ID when it
     * came without, so a single block is stored the same however it came.
     */
    public function normalizeValue(mixed $value, array $settings): mixed
    {
        $value = self::asList($value, $settings);

        return array_map(
            static fn(mixed $item): array => BlockInstance::normalize(is_array($item) ? $item : []),
            is_array($value) ? array_values($value) : [],
        );
    }

    public function blockModels(array $settings): array
    {
        $models = $settings['models'] ?? null;

        return is_array($models) ? array_values(array_filter($models, is_string(...))) : [];
    }

    public function blocks(mixed $value, array $settings): array
    {
        return array_values(array_filter(array_map(BlockInstance::read(...), is_array($value) ? $value : [])));
    }

    public function withBlocks(mixed $value, array $blocks, array $settings): mixed
    {
        return $blocks;
    }

    public function forSite(mixed $value, array $blocks, callable $record, array $settings): mixed
    {
        return ($settings['single'] ?? false) === true ? $blocks[0] ?? null : $blocks;
    }

    /**
     * What sites read changes shape with `single`, so it stays as it was
     * chosen.
     */
    public function fixedSettings(): array
    {
        return ['single'];
    }

    public function acceptsDefault(): bool
    {
        return false;
    }

    public function validations(): array
    {
        return [];
    }

    public function editors(array $settings): array
    {
        return ['blocks'];
    }

    public function canBeTitle(): bool
    {
        return false;
    }

    public function canBeListColumn(): bool
    {
        return false;
    }

    public function referencedModels(array $settings): array
    {
        return $this->blockModels($settings);
    }

    public function canReference(ModelKind $kind): bool
    {
        return $kind === ModelKind::Block;
    }

    public function referencedFields(array $settings): array
    {
        return [];
    }

    public function canReferenceField(string $type): bool
    {
        return false;
    }

    /**
     * Not filterable: what blocks link to is indexed by the record
     * repository, which knows the block models.
     */
    public function indexKind(): IndexKind
    {
        return IndexKind::None;
    }

    public function index(mixed $value, array $settings): array
    {
        return [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return null;
    }

    /**
     * The value as a list: in a `single` field, one block written as the
     * object sites read becomes a list of one.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function asList(mixed $value, array $settings): mixed
    {
        return ($settings['single'] ?? false) === true && is_array($value) && ! array_is_list($value) ? [$value] : $value;
    }
}
