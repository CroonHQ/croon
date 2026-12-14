<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Auth\Permission;
use Croon\Media\Asset;
use Croon\Media\AssetKind;
use Croon\Media\AssetQuery;
use Croon\Media\AssetSort;
use Croon\Media\FileTypes;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Pages through the media library: `kinds` (some of `image`, `video`,
 * `audio`, `document`, `file`; every kind when left out), `types` (media
 * types the library stores, only those: `application/zip` for archives),
 * `extensions` (only files with those extensions: `vtt`), and
 * `excludeTypes` (media types left out: a sharing image's picker leaves
 * out SVG); `folder`, only the assets filed directly in that folder, or in
 * the root with `folder: null` (the whole library when left out);
 * `unused: true`, only assets no record (draft or published, in any
 * language or block) and no setting uses; `search` (in uploaded names and
 * alt texts, without case or accents), `sort` (a field, descending
 * with `-`: `createdAt`, `name`, `type`, `size`, or `alt`, see
 * `AssetSort`; `-createdAt` by default), `limit` (1–100, default 50), and `offset`; or `ids` (up to
 * 100), those assets in that order. Filters combine, and `total` counts
 * what they all let through. Answers `assets` and `total`.
 */
final readonly class ListAssets extends AssetOperation
{
    public function name(): string
    {
        return 'assets.list';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Pages through the media library and returns `assets` and the `total` the filters let through. Filters combine, and `ids` instead fetches those assets in that order.',
            Shape::object([
                'kinds' => Shape::list('Only assets of these kinds; every kind when left out.', Shape::enum('Kind of asset.', AssetKind::names()))->optional(),
                'types' => Shape::list('Only assets of these media types, such as `application/zip`.', Shape::string('Media type the library stores.'))->optional(),
                'extensions' => Shape::list('Only assets whose file has one of these extensions, such as `vtt`.', Shape::string('Extension, without its dot.'))->optional(),
                'excludeTypes' => Shape::list('Leave out assets of these media types, such as `image/svg+xml`.', Shape::string('Media type the library stores.'))->optional(),
                'folder' => Shape::uuid('Only assets filed directly in this folder, or in the root when null; the whole library when left out.')->nullable()->optional(),
                'unused' => Shape::boolean('True for only assets no record and no setting uses. False by default.')->optional(),
                'search' => Shape::string('Text to find in uploaded names and alt texts, without case or accents.', maxLength: 100)->optional(),
                'sort' => Shape::enum('Order of the assets: a field, descending with a leading `-`. `type` groups by media type; `alt` puts images without alt text in the primary language first, then images with it, then other files. `-createdAt` (newest first) by default; `newest`, `oldest`, and `largest` are earlier names of `-createdAt`, `createdAt`, and `-size`.', AssetSort::accepted())->optional(),
                'limit' => Shape::integer('How many assets to return. 50 by default.', 1, 100)->optional(),
                'offset' => Shape::integer('How many assets to skip. 0 by default.', 0)->optional(),
                'ids' => Shape::list('Fetch exactly these assets, in this order, up to 100.', Shape::uuid('ID of an asset.'))->optional(),
            ]),
        );
    }

    public function parse(array $input): AssetQuery
    {
        $errors = [];
        $names = Lists::uniqueStrings($input['kinds'] ?? []);
        $kinds = [];

        foreach ($names ?? [] as $name) {
            $kind = AssetKind::tryFrom($name);
            $kinds = $kind === null ? $kinds : [...$kinds, $kind];
        }

        if ($names === null || count($kinds) !== count($names)) {
            $errors['kinds'] = 'invalid';
        }

        $excluded = Lists::uniqueStrings($input['excludeTypes'] ?? []);

        if ($excluded === null || array_diff($excluded, FileTypes::MEDIA_TYPES) !== []) {
            $errors['excludeTypes'] = 'invalid';
        }

        $types = Lists::uniqueStrings($input['types'] ?? []);

        if ($types === null || array_diff($types, FileTypes::MEDIA_TYPES) !== []) {
            $errors['types'] = 'invalid';
        }

        $extensions = FileTypes::extensions($input['extensions'] ?? []);

        if ($extensions === null) {
            $errors['extensions'] = 'invalid';
        }

        $absent = false;
        $folderId = self::folderKey($input, 'folder', $errors, $absent);
        $unused = $input['unused'] ?? false;

        if (! is_bool($unused)) {
            $errors['unused'] = 'invalid';
        }

        $search = $input['search'] ?? '';

        if (! is_string($search)) {
            $errors['search'] = 'invalid';
        } elseif (mb_strlen(trim($search)) > AssetQuery::SEARCH_MAX_LENGTH) {
            $errors['search'] = 'too_long';
        }

        $sort = AssetSort::fromInput(is_string($input['sort'] ?? null) ? $input['sort'] : '') ?? (isset($input['sort']) ? null : AssetSort::Newest);
        $limit = $input['limit'] ?? 50;
        $offset = $input['offset'] ?? 0;
        $ids = array_key_exists('ids', $input) ? Lists::uniqueStrings($input['ids']) : null;

        if ($sort === null) {
            $errors['sort'] = 'invalid';
        }

        if (! is_int($limit) || $limit < 1 || $limit > AssetQuery::MAX_LIMIT) {
            $errors['limit'] = 'invalid';
        }

        if (! is_int($offset) || $offset < 0) {
            $errors['offset'] = 'invalid';
        }

        if (array_key_exists('ids', $input) && ($ids === null || count($ids) > AssetQuery::MAX_LIMIT)) {
            $errors['ids'] = 'invalid';
        }

        if ($errors !== [] || ! is_string($search) || $sort === null || ! is_int($limit) || ! is_int($offset) || ! is_bool($unused)) {
            throw new ValidationFailed($errors);
        }

        return new AssetQuery($kinds, trim($search), $sort, $limit, $offset, $ids, $excluded ?? [], $types ?? [], ! $absent, $folderId, $unused, extensions: $extensions ?? [], locale: $this->schema->load()->primaryLocale());
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetQuery);

        if ($input->folderId !== null && $this->folders->find($input->folderId) === null) {
            throw new ValidationFailed(['folder' => 'unknown']);
        }

        $query = $input->unused ? $input->withReferences($this->usage->references($this->schema->load())) : $input;
        ['assets' => $assets, 'total' => $total] = $this->assets->search($query);

        return [
            'assets' => array_map(fn(Asset $asset): array => $this->presenter->forEditor($asset), $assets),
            'total' => $total,
        ];
    }
}
