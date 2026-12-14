<?php

declare(strict_types=1);

namespace Croon\Content\TypeScript;

use Croon\Schema\FieldTypes\SiteTypeNames;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;

/**
 * The names the generated types give a schema's models: the API name in
 * PascalCase followed by `Record` (collections and singletons) or `Block`,
 * so `news` is `NewsRecord` and `hero` is `HeroBlock`. API names are
 * unique whatever their case, so the names never clash with each other,
 * and the suffix keeps them apart from the shared types (`Asset`, `Seo`).
 * Inside a field named in `include`, the blocks in `$expanded` go by their
 * name with `Expanded`, the type whose relations are records.
 */
final readonly class ModelNames implements SiteTypeNames
{
    /**
     * @param  array<string, true>  $expanded  by block model ID
     */
    public function __construct(
        private Schema $schema,
        private array $expanded = [],
    ) {}

    public static function of(Model $model): string
    {
        return ucfirst($model->apiKey) . ($model->kind === ModelKind::Block ? 'Block' : 'Record');
    }

    public static function expanded(Model $model): string
    {
        return self::of($model) . 'Expanded';
    }

    public function records(array $modelIds): string
    {
        return self::union(array_map(
            self::of(...),
            array_filter($this->models($modelIds), static fn(Model $model): bool => $model->kind !== ModelKind::Block),
        ));
    }

    public function blocks(array $modelIds): string
    {
        return self::union(array_map(
            fn(Model $model): string => isset($this->expanded[$model->id]) ? self::expanded($model) : self::of($model),
            array_filter($this->models($modelIds), static fn(Model $model): bool => $model->kind === ModelKind::Block),
        ));
    }

    public function apiNames(array $modelIds): string
    {
        return self::union(array_map(static fn(Model $model): string => "'{$model->apiKey}'", $this->models($modelIds)));
    }

    /**
     * @param  list<string>  $modelIds
     * @return list<Model>
     */
    private function models(array $modelIds): array
    {
        return array_values(array_filter(array_map($this->schema->model(...), $modelIds)));
    }

    /**
     * @param  array<string>  $types
     */
    private static function union(array $types): string
    {
        return $types === [] ? 'never' : implode(' | ', $types);
    }
}
