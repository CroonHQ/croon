<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Content\FieldValues;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\ReferencesAssets;
use Croon\Schema\FieldTypes\SeoType;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Where an asset is used: the records whose fields hold it (media fields
 * and SEO images), or the fields inside their blocks, in their draft or
 * their published version, found through the value index, which holds
 * each asset ID under the field of the record that holds it; and the
 * project's SEO defaults (its favicon, iPhone icon, and sharing images).
 */
final readonly class AssetUsage
{
    private FieldValues $values;

    public function __construct(
        private RecordRepository $records,
        private FieldTypes $types,
        private ProjectSettingsRepository $settings,
    ) {
        $this->values = new FieldValues($types);
    }

    /**
     * The field types the usage is found with, to present the records
     * that use an asset.
     */
    public function types(): FieldTypes
    {
        return $this->types;
    }

    /**
     * Records using the asset, most recently changed first (at most
     * `$limit`), and how many there are; with `$reads`, only records of the
     * models it accepts are listed and counted.
     *
     * @param  (callable(Model): bool)|null  $reads
     * @return array{records: list<Record>, total: int}
     */
    public function find(string $assetId, Schema $schema, int $limit, ?callable $reads = null): array
    {
        return $this->records->linking($assetId, $this->fieldIds($schema, $reads), $limit);
    }

    /**
     * Where any asset can be used, so the library can list those used
     * nowhere in one query: the fields of every model that hold assets,
     * blocks included, and the assets the project's settings use.
     */
    public function references(Schema $schema): AssetReferences
    {
        return new AssetReferences($this->fieldIds($schema), $this->settings->seoDefaults()->assetIds());
    }

    /**
     * Media types the places using the asset refuse, so a new file keeps
     * to them: an SVG for a sharing image, in the SEO defaults or in a
     * record's SEO field, and for a media or gallery field set to refuse
     * SVGs (`svg: false`). A field is counted when a record holds the asset
     * anywhere in it, blocks included, which may refuse more than the one
     * place that needs it.
     *
     * @return list<string>
     */
    public function refusedTypes(string $assetId, Schema $schema): array
    {
        $refused = [];

        foreach ($this->settings->seoDefaults()->placesOf($assetId) as $place) {
            $refused = str_starts_with($place, 'locales.') ? [...$refused, ...SeoType::REFUSED_IMAGE_TYPES] : $refused;
        }

        $rules = $this->rules($assetId, $schema, static fn(AssetRules $rules): bool => $rules->refusedTypes !== []);

        return array_values(array_unique([...$refused, ...array_merge(...array_map(static fn(AssetRules $rules): array => $rules->refusedTypes, $rules))]));
    }

    /**
     * The extensions a new file of the asset may have, so the fields that
     * hold it and take only some keep accepting it; null when none limits
     * them. A field counts as in `refusedTypes()`, but not one that does
     * not accept the asset as it is (a block's other field, or one whose
     * settings changed since).
     *
     * @return list<string>|null
     */
    public function allowedExtensions(Asset $asset, Schema $schema): ?array
    {
        $lists = array_map(
            static fn(AssetRules $rules): array => $rules->extensions,
            $this->rules($asset->id, $schema, static fn(AssetRules $rules): bool => $rules->extensions !== [] && $rules->check($asset) === null),
        );

        return $lists === [] ? null : array_values(array_intersect(...$lists));
    }

    /**
     * The rules `$concerns` accepts among those of the fields that hold
     * the asset, and of the fields in their blocks.
     *
     * @param  callable(AssetRules): bool  $concerns
     * @return list<AssetRules>
     */
    private function rules(string $assetId, Schema $schema, callable $concerns): array
    {
        $found = [];

        foreach ($schema->models() as $model) {
            foreach ($model->kind->holdsContent() ? $model->fields : [] as $field) {
                $rules = [];

                foreach ($this->values->nestedFields($field, $schema) as $nested) {
                    $type = $this->types->find($nested->type);
                    $rules = $type instanceof ReferencesAssets ? [...$rules, $type->assetRules($nested->settings)] : $rules;
                }

                $rules = array_values(array_filter($rules, $concerns));

                if ($rules !== [] && $this->records->linking($assetId, [$field->id], 1)['total'] > 0) {
                    $found = [...$found, ...$rules];
                }
            }
        }

        return $found;
    }

    /**
     * IDs of the fields of records (not of blocks) whose values hold
     * assets, themselves or in their blocks; with `$reads`, only of the
     * models it accepts.
     *
     * @param  (callable(Model): bool)|null  $reads
     * @return list<string>
     */
    private function fieldIds(Schema $schema, ?callable $reads = null): array
    {
        $fieldIds = [];

        foreach ($schema->models() as $model) {
            if (! $model->kind->holdsContent() || ($reads !== null && ! $reads($model))) {
                continue;
            }

            foreach ($model->fields as $field) {
                foreach ($this->values->nestedFields($field, $schema) as $nested) {
                    if ($this->types->find($nested->type) instanceof ReferencesAssets) {
                        $fieldIds[$field->id] = $field->id;
                    }
                }
            }
        }

        return array_values($fieldIds);
    }

    /**
     * Where the project's settings use the asset: `seo.favicon`,
     * `seo.appleTouchIcon`, or `seo.locales.ca.image` for a language's
     * sharing image.
     *
     * @return list<string>
     */
    public function settings(string $assetId): array
    {
        return array_map(static fn(string $place): string => "seo.{$place}", $this->seoPlaces($assetId));
    }

    /**
     * Where the SEO defaults use the asset, without the `seo.` prefix:
     * `favicon`, `appleTouchIcon`, or `locales.ca.image`.
     *
     * @return list<string>
     */
    public function seoPlaces(string $assetId): array
    {
        return $this->settings->seoDefaults()->placesOf($assetId);
    }
}
