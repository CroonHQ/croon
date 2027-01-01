<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Content\Query\AvailableIn;
use Croon\Content\Query\ContentQuery;
use Croon\Content\Query\RecordQuery;
use Croon\Content\Query\Sort;
use Croon\Media\Asset;
use Croon\Media\AssetKind;
use Croon\Media\AssetPresenter;
use Croon\Media\AssetRepository;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\DescribesPage;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\JsonType;
use Croon\Schema\FieldTypes\ReferencesAssets;
use Croon\Schema\FieldTypes\ReferencesRecords;
use Croon\Schema\FieldTypes\SeoType;
use Croon\Schema\FieldTypes\ServesRecordLink;
use Croon\Schema\FieldTypes\SlugType;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Seo\SeoDefaults;
use Croon\Seo\SeoPresenter;
use Croon\Seo\SeoValue;

/**
 * Reads content for sites: one version per model (published, or drafts
 * when previewing; see `Versions`), one language, and related records one level deep for the
 * relation fields named in `include`. A record is available only in its
 * languages (those of the version shown), so lists leave out the others and
 * reading one answers nothing. A related record is only shown if its model
 * may be read by the caller and it exists, in that language, in the version
 * its model shows. Empty translated values fall back to the primary
 * language only for records written in it. Media fields always return
 * their assets, with URLs, alt text, and title in the language asked for
 * (or the primary one), in included records too; assets deleted since are
 * left out. Blocks return with their values by API name, read the same
 * way; naming a field that holds blocks in `include` expands the relations
 * inside its blocks, and such a field that also links to records always
 * lists them, in included records too, but not in those listed. SEO fields come with the `meta` of the record's page, computed
 * with the model's SEO fallback fields and the project's SEO defaults (see
 * `Croon\Seo\SeoPresenter`). A link to a record comes with what a site
 * needs to build its address, and a record with a slug field with its slug
 * in each language, for canonical addresses and language switchers: routes
 * belong to the site. Lists follow the model's default order when the query
 * names none.
 */
final readonly class ContentReader
{
    private RecordPresenter $presenter;

    private FieldValues $values;

    private HiddenFields $hidden;

    public function __construct(
        private RecordRepository $records,
        private RecordQuery $query,
        private FieldTypes $types,
        private AssetRepository $assets,
        private AssetPresenter $assetPresenter,
        private SeoDefaults $seo,
        private bool $noIndex,
    ) {
        $this->presenter = new RecordPresenter($types);
        $this->values = new FieldValues($types);
        $this->hidden = new HiddenFields($types->conditions(), $types);
    }

    /**
     * What `GET /api/content/{model}` answers, for the Content API and for
     * the panel's Try it: a page of a collection with its `meta`, or a
     * singleton's record (`data` null without one), in the versions the
     * caller reads.
     *
     * @param  callable(Model): bool  $canRead
     * @return array<string, mixed>
     */
    public function model(Model $model, Schema $schema, ContentQuery $query, callable $canRead, Versions $versions): array
    {
        if ($model->kind === ModelKind::Singleton) {
            return ['data' => $this->one($model, $schema, $query, $versions, $canRead, null)];
        }

        return $this->list($model, $schema, $query, $versions, $canRead);
    }

    /**
     * What `GET /api/content/{model}/{id}` answers, in the versions the
     * caller reads.
     *
     * @param  callable(Model): bool  $canRead
     * @return array{data: array<string, mixed>}|null null when no such record is available here
     */
    public function record(Model $model, Schema $schema, ContentQuery $query, callable $canRead, Versions $versions, string $id): ?array
    {
        $record = $this->one($model, $schema, $query, $versions, $canRead, $id);

        return $record === null ? null : ['data' => $record];
    }

    /**
     * Records of a model in the order the query asks for, or else in the
     * model's default order, or else newest first.
     *
     * @param  callable(Model): bool  $canRead
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, limit: int, offset: int}}
     */
    public function list(Model $model, Schema $schema, ContentQuery $query, Versions $versions, callable $canRead): array
    {
        $default = $query->sorts === [] ? Sort::byDefault($model, $this->types, $query->locale) : null;
        $sorts = $default === null ? $query->sorts : [$default];
        $result = $this->query->run($model->id, $versions->of($model->id), $query->conditions, $sorts, $query->limit, $query->offset, $query->ids, self::availableIn($query, $schema));

        return [
            'data' => $this->present($result['records'], $model, $schema, $query, $versions, $canRead),
            'meta' => ['total' => $result['total'], 'limit' => $query->limit, 'offset' => $query->offset],
        ];
    }

    /**
     * One record by ID, or the record of a singleton when `$id` is null.
     *
     * @param  callable(Model): bool  $canRead
     * @return array<string, mixed>|null
     */
    private function one(Model $model, Schema $schema, ContentQuery $query, Versions $versions, callable $canRead, ?string $id): ?array
    {
        $result = $this->query->run($model->id, $versions->of($model->id), [], [], 1, 0, $id === null ? null : [$id], self::availableIn($query, $schema));

        return $this->present($result['records'], $model, $schema, $query, $versions, $canRead)[0] ?? null;
    }

    /**
     * @param  list<Record>  $records
     * @param  callable(Model): bool  $canRead
     * @return list<array<string, mixed>>
     */
    private function present(array $records, Model $model, Schema $schema, ContentQuery $query, Versions $versions, callable $canRead): array
    {
        $version = $versions->of($model->id);
        $included = array_column($query->include, null, 'id');
        $ids = [];
        $named = [];

        foreach ($records as $record) {
            foreach ($model->fields as $field) {
                $value = $this->shownValue($record, $field, $version, $query->locale, $schema);
                $ids += $this->textLinks($field, $value, $schema);

                if (isset($included[$field->id])) {
                    $named += $this->relationIds($field, $value, $schema);
                }
            }
        }

        $related = $this->related(array_values($ids + $named), $schema, $query, $versions, $canRead);
        $linked = [];

        // Included records keep the links of their texts; the records those name come without theirs.
        foreach (array_intersect_key($related, $named) as [$item, $itemModel]) {
            foreach ($itemModel->fields as $field) {
                $linked += $this->textLinks($field, $this->shownValue($item, $field, $versions->of($itemModel->id), $query->locale, $schema), $schema);
            }
        }

        $related += $this->related(array_values(array_diff_key($linked, $related)), $schema, $query, $versions, $canRead);
        $shown = [...array_map(static fn(Record $record): array => [$record, $model], $records), ...array_values($related)];
        $pages = new SeoPresenter($this->seo, $this->noIndex, $query->locale, $schema->primaryLocale());
        $asset = $this->assetFinder($shown, $schema, $query, $versions, $pages);
        $pageAsset = static function (string $id) use ($asset): mixed {
            $found = $asset($id);

            return is_array($found) ? array_diff_key($found, ['placeholder' => true]) : $found;
        };
        $target = $this->linkFinder($shown, $related, $schema, $query, $versions, $canRead);
        $present = fn(Record $item, Model $itemModel, callable $link): array => $this->withPages($this->presenter->forSite(
            $item,
            $versions->of($itemModel->id),
            $itemModel,
            $query->locale,
            RecordLocales::fallback($item->locales($versions->of($itemModel->id)), $schema),
            expand: $this->expansions($itemModel, $schema, $asset, $target, $link, []),
        ), $item, $itemModel, $schema, $query, $versions->of($itemModel->id), $pages, $pageAsset);
        $unlinked = array_map(static fn(array $item): array => $present($item[0], $item[1], static fn(string $id): mixed => null), $related);
        $presented = [
            ...$unlinked,
            ...array_map(static fn(array $item): array => $present($item[0], $item[1], static fn(string $id): mixed => $unlinked[$id] ?? null), array_intersect_key($related, $named)),
        ];
        $expand = $this->expansions($model, $schema, $asset, $target, static fn(string $id): mixed => $presented[$id] ?? null, $included);

        return array_map(
            fn(Record $record): array => $this->withPages($this->presenter->forSite(
                $record,
                $version,
                $model,
                $query->locale,
                RecordLocales::fallback($record->locales($version), $schema),
                $query->fields,
                $expand,
            ), $record, $model, $schema, $query, $version, $pages, $pageAsset),
            $records,
        );
    }

    /**
     * The records that the links of a field's texts name: of one that holds
     * blocks and also links to records, at any depth, by ID.
     *
     * @return array<string, string>
     */
    private function textLinks(Field $field, mixed $value, Schema $schema): array
    {
        return $this->linkedIds($field, $value, $schema, static fn(FieldType $type): bool => $type instanceof ContainsBlocks);
    }

    /**
     * The records that a field and the fields inside its blocks point at,
     * by ID.
     *
     * @return array<string, string>
     */
    private function relationIds(Field $field, mixed $value, Schema $schema): array
    {
        return $this->linkedIds($field, $value, $schema, static fn(FieldType $type): bool => ! $type instanceof ContainsBlocks);
    }

    /**
     * @param  callable(FieldType): bool  $wanted
     * @return array<string, string>
     */
    private function linkedIds(Field $field, mixed $value, Schema $schema, callable $wanted): array
    {
        $ids = [];

        $this->values->visit($field, $value, $schema, function (Field $visited, mixed $visitedValue) use (&$ids, $wanted): void {
            $type = $this->types->find($visited->type);

            if ($type instanceof ReferencesRecords && $wanted($type)) {
                foreach ($type->recordIds($visitedValue, $visited->settings) as $id) {
                    $ids[$id] = $id;
                }
            }
        });

        return $ids;
    }

    /**
     * A record as sites read it with its slug in each language, and each
     * of its SEO fields (those returned) as `SeoPresenter` serves them: the
     * value with its image as an asset, and the `meta` of the record's
     * page, even when the field is empty.
     *
     * @param  array<string, mixed>  $output
     * @param  callable(string): mixed  $asset  assets without their placeholder, as no page shows these images
     * @return array<string, mixed>
     */
    private function withPages(array $output, Record $record, Model $model, Schema $schema, ContentQuery $query, Version $version, SeoPresenter $pages, callable $asset): array
    {
        $readable = $query->preview ? $schema->localeCodes() : $schema->publicLocaleCodes();
        $locales = array_values(array_intersect(RecordLocales::codes($record->locales($version), $schema), $readable));
        $slugs = $this->recordSlugs($record, $model, $version, $locales);

        if ($slugs !== null && is_array($output['meta'] ?? null)) {
            $output['meta'] = [...$output['meta'], 'slugs' => (object) $slugs];
        }

        $hidden = $this->presenter->hiddenForSite($model, $record->values($version) ?? [], $query->locale, RecordLocales::fallback($record->locales($version), $schema));

        foreach ($model->fields as $field) {
            $type = $this->types->find($field->type);

            // A hidden SEO field is served as an empty one: the page's defaults and fallbacks.
            if ($type instanceof DescribesPage && array_key_exists($field->apiKey, $output)) {
                $output[$field->apiKey] = $pages->page(
                    $type->page(in_array($field->id, $hidden, true) ? null : $this->shownValue($record, $field, $version, $query->locale, $schema)),
                    $this->recordTitle($record, $model, $version, $query->locale, $schema),
                    $asset,
                    $locales,
                    $this->seoFallback($record, $model, $version, $query->locale, $schema, $asset),
                );
            }
        }

        return $output;
    }

    /**
     * What the model's SEO fallback fields say of the record in a
     * language, as an SEO value: their title and description on one line,
     * and the first image of the image field that sharing cards can show
     * (never an SVG, which social networks do not show).
     *
     * @param  callable(string): mixed  $asset
     */
    private function seoFallback(Record $record, Model $model, Version $version, string $locale, Schema $schema, callable $asset): SeoValue
    {
        $fallbacks = $model->seoFallbacks;

        if ($fallbacks === null) {
            return new SeoValue();
        }

        $text = function (?string $id) use ($record, $model, $version, $locale, $schema): ?string {
            $field = $id === null ? null : $model->field($id);
            // A field whose type is missing is not served, as a fallback either.
            $value = $field === null || ! $this->types->provides($field) ? null : $this->shownValue($record, $field, $version, $locale, $schema);

            return is_string($value) ? $value : null;
        };
        $imageField = $fallbacks->image === null ? null : $model->field($fallbacks->image);
        $imageType = $imageField === null ? null : $this->types->find($imageField->type);
        $imageValue = $imageField === null ? null : $this->shownValue($record, $imageField, $version, $locale, $schema);
        $image = null;

        foreach ($imageType instanceof ReferencesAssets && $imageValue !== null ? $imageType->assetIds($imageValue, $imageField->settings) : [] as $id) {
            $found = $asset($id);

            if (is_array($found) && ($found['kind'] ?? null) === AssetKind::Image->value && ! in_array($found['mime'] ?? null, SeoType::REFUSED_IMAGE_TYPES, true)) {
                $image = $id;

                break;
            }
        }

        return SeoValue::from(['title' => $text($fallbacks->title), 'description' => $text($fallbacks->description), 'image' => $image]);
    }

    /**
     * The record's title in a language, which names its page: its
     * model's title field, or else its first field that can be a title and
     * has a value.
     */
    private function recordTitle(Record $record, Model $model, Version $version, string $locale, Schema $schema): ?string
    {
        $candidates = array_filter(
            $model->fields,
            fn(Field $field): bool => $this->types->provides($field)
                && ($model->titleField === null ? $this->types->find($field->type)?->canBeTitle() === true : $field->id === $model->titleField),
        );

        foreach ($candidates as $field) {
            $value = $this->shownValue($record, $field, $version, $locale, $schema);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * Reads the records that links in `$shown` point at, at any depth, and
     * returns how a record ID becomes what a link needs to show it: its
     * model's API name, its slug, and its title, or null for a record the
     * caller cannot see here.
     *
     * @param  list<array{0: Record, 1: Model}>  $shown
     * @param  array<string, array{0: Record, 1: Model}>  $related
     * @param  callable(Model): bool  $canRead
     * @return callable(string): (array{model: string, slug: string|null, title: string|null}|null)
     */
    private function linkFinder(array $shown, array $related, Schema $schema, ContentQuery $query, Versions $versions, callable $canRead): callable
    {
        $ids = [];

        foreach ($shown as [$record, $model]) {
            foreach ($model->fields as $field) {
                $value = $this->shownValue($record, $field, $versions->of($model->id), $query->locale, $schema);

                $this->values->visit($field, $value, $schema, function (Field $visited, mixed $visitedValue) use (&$ids): void {
                    $type = $this->types->find($visited->type);

                    foreach ($type instanceof ServesRecordLink ? $type->recordIds($visitedValue, $visited->settings) : [] as $id) {
                        $ids[$id] = $id;
                    }
                });
            }
        }

        $targets = $related + $this->related(array_values(array_diff_key($ids, $related)), $schema, $query, $versions, $canRead);

        return function (string $id) use ($targets, $schema, $query, $versions): ?array {
            [$record, $model] = $targets[$id] ?? [null, null];

            if ($record === null || $model === null) {
                return null;
            }

            $version = $versions->of($model->id);

            return [
                'model' => $model->apiKey,
                'slug' => $this->recordSlug($record, $model, $version, $query->locale),
                'title' => $this->recordTitle($record, $model, $version, $query->locale, $schema),
            ];
        };
    }

    /**
     * The record's own slug in a language, from its first slug field. A
     * translated slug never falls back to another language: sites find
     * records by slug, and a filter only matches what a language stores.
     */
    private function recordSlug(Record $record, Model $model, Version $version, string $locale): ?string
    {
        foreach ($model->fields as $field) {
            if ($this->types->find($field->type) instanceof SlugType) {
                $value = ($record->values($version) ?? [])[$field->id] ?? null;
                $slug = $field->localized && is_array($value) ? $value[$locale] ?? null : $value;

                return is_string($slug) && $slug !== '' ? $slug : null;
            }
        }

        return null;
    }

    /**
     * The record's own slug in each of these languages, leaving out those
     * without one; null for a model without a slug field.
     *
     * @param  list<string>  $locales
     * @return array<string, string>|null
     */
    private function recordSlugs(Record $record, Model $model, Version $version, array $locales): ?array
    {
        foreach ($model->fields as $field) {
            if ($this->types->find($field->type) instanceof SlugType) {
                $slugs = array_map(fn(string $locale): ?string => $this->recordSlug($record, $model, $version, $locale), array_combine($locales, $locales));

                return array_filter($slugs, is_string(...));
            }
        }

        return null;
    }

    /**
     * How the values of a model's fields turn into what sites read: assets
     * instead of their IDs, blocks with their values by API name, and, for
     * the fields in `$included`, records instead of relation IDs. Linked
     * records come from `$record`; without it they are left out, as in
     * related records, whose own relations are not expanded.
     *
     * @param  callable(string): mixed  $asset
     * @param  callable(string): (array{model: string, slug: string|null, title: string|null}|null)  $target
     * @param  callable(string): mixed  $record
     * @param  array<string, Field>  $included  by field ID
     * @return array<string, callable(mixed): mixed>
     */
    private function expansions(Model $model, Schema $schema, callable $asset, callable $target, callable $record, array $included): array
    {
        $expand = [];

        foreach ($model->fields as $field) {
            $type = $this->types->find($field->type);

            // SEO fields are served with their page's meta instead (`withPages`).
            if ($type instanceof DescribesPage) {
                continue;
            }

            if ($type instanceof ReferencesAssets || $type instanceof ContainsBlocks || $type instanceof ServesRecordLink || isset($included[$field->id])) {
                $relations = isset($included[$field->id]) ? $record : null;
                $expand[$field->id] = fn(mixed $value): mixed => $this->forSite($field, $value, $schema, $asset, $target, $relations, $record);
            }
        }

        return $expand;
    }

    /**
     * One value of a field as sites read it.
     *
     * @param  callable(string): mixed  $asset
     * @param  callable(string): (array{model: string, slug: string|null, title: string|null}|null)  $target
     * @param  (callable(string): mixed)|null  $relations  records for relations, or null to keep their IDs
     * @param  callable(string): mixed  $link  records for the record links of a field that holds blocks
     */
    private function forSite(Field $field, mixed $value, Schema $schema, callable $asset, callable $target, ?callable $relations, callable $link): mixed
    {
        $type = $this->types->find($field->type);

        if ($type instanceof JsonType) {
            return $type->open($value);
        }

        // A type that serves several of these presents each part of its value in turn.
        $served = $type instanceof ReferencesAssets ? $type->withAssets($value, $asset, $field->settings) : $value;
        $served = $type instanceof ServesRecordLink ? $type->linkForSite($served, $target, $field->settings) : $served;

        if ($served !== null && $type instanceof ContainsBlocks) {
            $blocks = [];

            foreach ($type->blocks($value, $field->settings) as $block) {
                $blockModel = $schema->model($block['type']);

                if ($blockModel === null) {
                    continue;
                }

                $output = ['id' => $block['id'], 'type' => $blockModel->apiKey];
                $hidden = $this->hidden->of($blockModel, array_filter($block['values'], is_string(...), ARRAY_FILTER_USE_KEY), null);

                // A field whose type is missing is not served, in blocks either; one the block's values hide is served empty.
                foreach (array_filter($blockModel->fields, $this->types->provides(...)) as $inner) {
                    $innerValue = in_array($inner->id, $hidden, true) ? null : $block['values'][$inner->id] ?? null;
                    $output[$inner->apiKey] = $innerValue === null ? $this->presenter->emptyForSite($inner) : $this->forSite($inner, $innerValue, $schema, $asset, $target, $relations, $link);
                }

                $blocks[] = $output;
            }

            return $type->forSite($served, $blocks, $link, $field->settings);
        }

        $isRelation = $type instanceof ReferencesRecords && ! $type instanceof ServesRecordLink && ! $type instanceof ReferencesAssets;

        return $relations !== null && $isRelation ? self::expand($served, $relations) : $served;
    }

    /**
     * Reads the assets that `$shown` hold, at any depth and in every
     * language, at once, with those of the SEO defaults when a model has
     * SEO fields, and returns how an asset ID becomes what sites read
     * (null for an asset deleted since).
     *
     * @param  list<array{0: Record, 1: Model}>  $shown
     * @return callable(string): mixed
     */
    private function assetFinder(array $shown, Schema $schema, ContentQuery $query, Versions $versions, SeoPresenter $pages): callable
    {
        $ids = [];

        foreach ($shown as [$record, $model]) {
            $values = $record->values($versions->of($model->id)) ?? [];

            foreach ($model->fields as $field) {
                if ($this->types->find($field->type) instanceof DescribesPage) {
                    foreach ($pages->assetIds() as $id) {
                        $ids[$id] = $id;
                    }
                }

                foreach ($this->values->assetReferences($field, $values[$field->id] ?? null, $schema) as $reference) {
                    foreach ($reference['ids'] as $id) {
                        $ids[$id] = $id;
                    }
                }
            }
        }

        $presented = array_map(
            fn(Asset $asset): array => $this->assetPresenter->forSite($asset, $query->locale, $schema->primaryLocale(), $query->placeholders),
            $this->assets->findMany(array_values($ids)),
        );

        return static fn(string $id): mixed => $presented[$id] ?? null;
    }

    /**
     * Replaces one ID or a list of them by what `$find` gives for each;
     * IDs it gives nothing for are dropped from lists.
     *
     * @param  callable(string): mixed  $find
     */
    private static function expand(mixed $value, callable $find): mixed
    {
        if (is_string($value)) {
            return $find($value);
        }

        $found = [];

        foreach (is_array($value) ? $value : [] as $id) {
            $item = is_string($id) ? $find($id) : null;

            if ($item !== null) {
                $found[] = $item;
            }
        }

        return $found;
    }

    /**
     * The value of a field in the version and language shown, falling back
     * to the record's primary language for a translated one.
     */
    private function shownValue(Record $record, Field $field, Version $version, string $locale, Schema $schema): mixed
    {
        $value = ($record->values($version) ?? [])[$field->id] ?? null;

        if (! $field->localized) {
            return $value;
        }

        $fallback = RecordLocales::fallback($record->locales($version), $schema);

        return is_array($value) ? $value[$locale] ?? ($fallback === null ? null : $value[$fallback] ?? null) : null;
    }

    private static function availableIn(ContentQuery $query, Schema $schema): AvailableIn
    {
        return new AvailableIn($query->locale, $schema->localeCodes());
    }

    /**
     * The records with these IDs that the caller may see, with their
     * models, keyed by ID: existing in the version their model shows,
     * available in the language asked for, of a model it reads.
     *
     * @param  list<string>  $ids
     * @param  callable(Model): bool  $canRead
     * @return array<string, array{0: Record, 1: Model}>
     */
    private function related(array $ids, Schema $schema, ContentQuery $query, Versions $versions, callable $canRead): array
    {
        $presented = [];

        foreach ($this->records->findMany($ids) as $id => $related) {
            $relatedModel = $schema->model($related->modelId);
            $version = $versions->of($related->modelId);
            $values = $related->values($version);
            $locales = $related->locales($version);

            if ($relatedModel !== null && $values !== null && $canRead($relatedModel) && RecordLocales::includes($locales, $query->locale, $schema)) {
                $presented[$id] = [$related, $relatedModel];
            }
        }

        return $presented;
    }
}
