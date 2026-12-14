<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * What to list from the media library: assets of some kinds (all when
 * empty), of some media types (`types`, all when empty), and with some
 * extensions (`extensions`, all when empty), but not of `excludeTypes`; with `inFolder`, only those filed directly in
 * `folderId` (the root when null); with `unused`, only those no record
 * or setting holds, which `unusedBesides` names once known; with
 * `samples`, only sample assets; whose uploaded
 * name or alt text holds `search`; or those with `ids` in that order. In
 * `sort` order, `limit` at a time from `offset`; `locale`, the primary
 * language, is the one whose alt text the alt text orders read.
 */
final readonly class AssetQuery
{
    public const int MAX_LIMIT = 100;

    public const int SEARCH_MAX_LENGTH = 100;

    /**
     * @param  list<AssetKind>  $kinds
     * @param  list<string>|null  $ids
     * @param  list<string>  $excludeTypes
     * @param  list<string>  $types
     * @param  AssetReferences|null  $unusedBesides  where assets are used, for `unused`
     * @param  list<string>  $extensions  as stored names have them
     */
    public function __construct(
        public array $kinds = [],
        public string $search = '',
        public AssetSort $sort = AssetSort::Newest,
        public int $limit = 50,
        public int $offset = 0,
        public ?array $ids = null,
        public array $excludeTypes = [],
        public array $types = [],
        public bool $inFolder = false,
        public ?string $folderId = null,
        public bool $unused = false,
        public ?AssetReferences $unusedBesides = null,
        public bool $samples = false,
        public array $extensions = [],
        public string $locale = 'en',
    ) {}

    /**
     * The same query, told where assets are used, so `unused` can apply.
     */
    public function withReferences(AssetReferences $references): self
    {
        return new self(
            $this->kinds,
            $this->search,
            $this->sort,
            $this->limit,
            $this->offset,
            $this->ids,
            $this->excludeTypes,
            $this->types,
            $this->inFolder,
            $this->folderId,
            $this->unused,
            $references,
            $this->samples,
            $this->extensions,
            $this->locale,
        );
    }
}
