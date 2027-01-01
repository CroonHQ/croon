<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Config\DatabaseDriver;
use Croon\Database\Connection;
use Croon\Schema\CanonicalJson;
use Croon\Support\TextFold;
use LogicException;

/**
 * Stores the media library's assets in the `assets` table.
 */
final readonly class AssetRepository
{
    public function __construct(private Connection $connection) {}

    public function find(string $id): ?Asset
    {
        $row = $this->connection->fetchAll('SELECT * FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id])[0] ?? null;

        return $row === null ? null : Asset::fromRow($row);
    }

    /**
     * Assets with these IDs, by ID.
     *
     * @param  list<string>  $ids
     * @return array<string, Asset>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        [$placeholders, $parameters] = self::inList('id', $ids);
        $assets = array_map(Asset::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . " WHERE id IN ({$placeholders})",
            $parameters,
        ));

        return array_column($assets, null, 'id');
    }

    /**
     * Assets in ID order, after `$afterId` when given, for work that goes
     * through the whole library in batches.
     *
     * @return list<Asset>
     */
    public function batch(?string $afterId, int $limit): array
    {
        return array_map(Asset::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE id > :after ORDER BY id LIMIT ' . max(1, $limit),
            ['after' => $afterId ?? ''],
        ));
    }

    /**
     * Sample assets, oldest first, up to `$limit`: the files samples are
     * made with.
     *
     * @return list<Asset>
     */
    public function samples(int $limit): array
    {
        return array_map(Asset::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE sample = 1 ORDER BY created_at, id LIMIT ' . max(1, $limit),
        ));
    }

    /**
     * How many sample assets the library has.
     */
    public function countSamples(): int
    {
        $count = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE sample = 1');

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Marks an asset as a sample, or makes it an ordinary one, as a
     * content package or a seeder that carries it says.
     */
    public function markSample(string $id, bool $sample): void
    {
        $this->connection->execute('UPDATE ' . $this->table() . ' SET sample = :sample WHERE id = :id', ['id' => $id, 'sample' => (int) $sample]);
    }

    public function count(): int
    {
        $count = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->table());

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The oldest asset with these contents, if any: the same SHA-256 hash.
     */
    public function findByHash(string $hash): ?Asset
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE hash = :hash ORDER BY created_at, id LIMIT 1',
            ['hash' => $hash],
        )[0] ?? null;

        return $row === null ? null : Asset::fromRow($row);
    }

    /**
     * A page of the library, and how many assets match in all.
     *
     * @return array{assets: list<Asset>, total: int}
     */
    public function search(AssetQuery $query): array
    {
        [$where, $parameters] = $this->conditions($query);
        $rows = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . " WHERE {$where} ORDER BY {$query->sort->orderBy()}"
            . ' LIMIT ' . max(1, $query->limit) . ' OFFSET ' . max(0, $query->offset),
            [...$parameters, ...$query->sort->parameters($query->locale)],
        );
        $assets = array_map(Asset::fromRow(...), $rows);
        $total = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->table() . " WHERE {$where}", $parameters);

        if ($query->ids !== null) {
            $byId = array_column($assets, null, 'id');
            $assets = array_values(array_filter(array_map(static fn(string $id): ?Asset => $byId[$id] ?? null, $query->ids)));
        }

        return ['assets' => $assets, 'total' => is_numeric($total) ? (int) $total : 0];
    }

    public function insert(Asset $asset): void
    {
        $this->connection->execute(
            'INSERT INTO ' . $this->table()
            . ' (id, kind, mime, size, name, file, width, height, orientation, hash, focal_x, focal_y, alt, title, search_text, revision,'
            . ' created_by, updated_by, created_at, updated_at, folder_id, copy_width, copy_height, copy_mime, sample)'
            . ' VALUES (:id, :kind, :mime, :size, :name, :file, :width, :height, :orientation, :hash, :focal_x, :focal_y, :alt, :title,'
            . ' :search_text, :revision, :created_by, :updated_by, :created_at, :updated_at, :folder_id, :copy_width, :copy_height, :copy_mime, :sample)',
            self::columns($asset) + ['created_by' => $asset->createdBy, 'created_at' => $asset->createdAt, 'folder_id' => $asset->folderId],
        );
    }

    public function update(Asset $asset): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET kind = :kind, mime = :mime, size = :size, name = :name, file = :file, width = :width,'
            . ' height = :height, orientation = :orientation, hash = :hash, focal_x = :focal_x, focal_y = :focal_y, alt = :alt,'
            . ' title = :title, search_text = :search_text, revision = :revision, updated_by = :updated_by, updated_at = :updated_at,'
            . ' copy_width = :copy_width, copy_height = :copy_height, copy_mime = :copy_mime, sample = :sample WHERE id = :id',
            self::columns($asset),
        );
    }

    /**
     * Writes `$asset`'s texts (and who changed them, when, and whether it
     * is still a sample), only while the asset is at `$asset`'s revision:
     * a replacement saved since keeps its file. Answers the rows written,
     * which MySQL counts as 0 when nothing differs.
     */
    public function updateTexts(Asset $asset): int
    {
        $columns = self::columns($asset);

        return $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET alt = :alt, title = :title, search_text = :search_text, updated_by = :updated_by,'
            . ' updated_at = :updated_at, sample = :sample WHERE id = :id AND revision = :revision',
            array_intersect_key($columns, array_flip(['id', 'alt', 'title', 'search_text', 'updated_by', 'updated_at', 'sample', 'revision'])),
        );
    }

    /**
     * The asset's revision as it is now, not as the transaction first saw
     * the database, locked until the transaction ends (`FOR UPDATE` on
     * MySQL; on SQLite the transaction's write already serializes); null
     * when it is gone.
     */
    public function currentRevision(string $id): ?int
    {
        $revision = $this->connection->fetchValue(
            'SELECT revision FROM ' . $this->table() . ' WHERE id = :id'
            . ($this->connection->driver === DatabaseDriver::Mysql ? ' FOR UPDATE' : ''),
            ['id' => $id],
        );

        return is_numeric($revision) ? (int) $revision : null;
    }

    /**
     * Takes the revision after `$asset`'s for it, only while the asset is
     * still at the revision it was read at; false when another change took
     * it first. Taken before any file of the new revision is written, so
     * two changes from the same read never write to the same folder: the
     * second waits for the first's transaction and then finds the revision
     * gone.
     */
    public function reserveNextRevision(Asset $asset): bool
    {
        return $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET revision = :next WHERE id = :id AND revision = :revision',
            ['id' => $asset->id, 'revision' => $asset->revision, 'next' => $asset->revision + 1],
        ) === 1;
    }

    /**
     * Images whose placeholder is still to be made, newest first, so an
     * upload goes before those that were there; `$after` names the last one
     * already seen.
     *
     * @return list<Asset>
     */
    public function withoutPlaceholder(int $limit, ?string $after = null): array
    {
        return array_map(Asset::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE placeholder_pending = 1 AND kind = :kind'
                . ($after === null ? '' : ' AND id < :after') . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            ['kind' => AssetKind::Image->value, ...($after === null ? [] : ['after' => $after])],
        ));
    }

    /**
     * Takes the making of an image's placeholder, which nobody tries again
     * from then on; false when another request took it first, or its files
     * moved to another revision since it was read.
     */
    public function claimPlaceholder(Asset $asset): bool
    {
        return $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET placeholder_pending = 0 WHERE id = :id AND revision = :revision AND placeholder_pending = 1',
            ['id' => $asset->id, 'revision' => $asset->revision],
        ) === 1;
    }

    /**
     * Stores an image's placeholder, only while its file is the one it was
     * made from.
     */
    public function savePlaceholder(Asset $asset, string $placeholder): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET placeholder = :placeholder, placeholder_pending = 0 WHERE id = :id AND hash = :hash',
            ['id' => $asset->id, 'hash' => $asset->hash, 'placeholder' => $placeholder],
        );
    }

    /**
     * Drops an image's placeholder and has it made again.
     */
    public function renewPlaceholder(string $id): void
    {
        $this->connection->execute('UPDATE ' . $this->table() . ' SET placeholder = NULL, placeholder_pending = 1 WHERE id = :id', ['id' => $id]);
    }

    public function delete(string $id): void
    {
        $this->connection->execute('DELETE FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id]);
    }

    /**
     * Files the assets with these IDs in a folder, or in the root with null.
     *
     * @param  list<string>  $ids
     */
    public function moveTo(array $ids, ?string $folderId): void
    {
        if ($ids === []) {
            return;
        }

        [$placeholders, $parameters] = self::inList('id', $ids);

        $this->connection->execute(
            'UPDATE ' . $this->table() . " SET folder_id = :folder WHERE id IN ({$placeholders})",
            $parameters + ['folder' => $folderId],
        );
    }

    /**
     * Moves every asset of one folder into another, or into the root with
     * null.
     */
    public function moveFolderContents(string $fromFolderId, ?string $toFolderId): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->table() . ' SET folder_id = :to WHERE folder_id = :from',
            ['from' => $fromFolderId, 'to' => $toFolderId],
        );
    }

    /**
     * How many assets each folder holds directly, by folder ID; folders
     * without assets are left out.
     *
     * @return array<string, int>
     */
    public function countsByFolder(): array
    {
        $counts = [];

        foreach ($this->connection->fetchAll('SELECT folder_id, COUNT(*) AS assets FROM ' . $this->table() . ' WHERE folder_id IS NOT NULL GROUP BY folder_id') as $row) {
            if (is_string($row['folder_id'] ?? null) && is_numeric($row['assets'] ?? null)) {
                $counts[$row['folder_id']] = (int) $row['assets'];
            }
        }

        return $counts;
    }

    /**
     * @return array{0: string, 1: array<string, string|null>}
     */
    private function conditions(AssetQuery $query): array
    {
        $conditions = ['1 = 1'];
        $parameters = [];

        if ($query->kinds !== []) {
            [$kinds, $kindParameters] = self::inList('kind', array_map(static fn(AssetKind $kind): string => $kind->value, $query->kinds));
            $conditions[] = "kind IN ({$kinds})";
            $parameters += $kindParameters;
        }

        if ($query->types !== []) {
            [$types, $typeParameters] = self::inList('type', $query->types);
            $conditions[] = "mime IN ({$types})";
            $parameters += $typeParameters;
        }

        if ($query->excludeTypes !== []) {
            [$types, $typeParameters] = self::inList('mime', $query->excludeTypes);
            $conditions[] = "mime NOT IN ({$types})";
            $parameters += $typeParameters;
        }

        if ($query->extensions !== []) {
            // Names are slugs and extensions letters and digits: nothing to escape in either.
            $patterns = [];

            foreach ($query->extensions as $index => $extension) {
                $patterns[] = "file LIKE :extension{$index}";
                $parameters["extension{$index}"] = "%.{$extension}";
            }

            $conditions[] = '(' . implode(' OR ', $patterns) . ')';
        }

        if ($query->ids !== null) {
            [$ids, $idParameters] = self::inList('id', $query->ids === [] ? [''] : $query->ids);
            $conditions[] = "id IN ({$ids})";
            $parameters += $idParameters;
        }

        if ($query->inFolder) {
            // An asset whose folder was deleted meanwhile (a move that crossed the deletion) is at the root.
            $conditions[] = $query->folderId === null
                ? '(folder_id IS NULL OR folder_id NOT IN (SELECT id FROM ' . $this->connection->table('asset_folders') . '))'
                : 'folder_id = :folder';
            $parameters += $query->folderId === null ? [] : ['folder' => $query->folderId];
        }

        if ($query->samples) {
            $conditions[] = 'sample = 1';
        }

        if ($query->unused) {
            [$unused, $unusedParameters] = $this->unused(
                $query->unusedBesides ?? throw new LogicException('Listing unused assets needs where assets are used.'),
            );
            $conditions[] = $unused;
            $parameters += $unusedParameters;
        }

        if ($query->search !== '') {
            // Without case or accents, as record titles are searched (`TitleSearch`): both sides are folded.
            $parameters['search'] = '%' . strtr((new TextFold())->fold($query->search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "search_text LIKE :search ESCAPE '!'";
        }

        return [implode(' AND ', $conditions), $parameters];
    }

    /**
     * Assets no record and no setting holds: none of the value index's
     * rows of the fields that hold assets (in any version, language, or
     * block), read once as a set rather than asset by asset, and none of
     * the settings' assets.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function unused(AssetReferences $references): array
    {
        $conditions = [];
        $parameters = [];

        if ($references->fieldIds !== []) {
            [$fields, $fieldParameters] = self::inList('usedField', $references->fieldIds);
            $conditions[] = 'id NOT IN (SELECT text_value FROM ' . $this->connection->table('record_values')
                . " WHERE field_id IN ({$fields}) AND text_value IS NOT NULL)";
            $parameters += $fieldParameters;
        }

        if ($references->assetIds !== []) {
            [$ids, $idParameters] = self::inList('usedAsset', $references->assetIds);
            $conditions[] = "id NOT IN ({$ids})";
            $parameters += $idParameters;
        }

        return [$conditions === [] ? '1 = 1' : implode(' AND ', $conditions), $parameters];
    }

    /**
     * What the library searches for an asset: its uploaded name and its alt
     * texts, one a line, folded by `TextFold`.
     *
     * @param  array<mixed>  $alt  alt texts by language
     */
    public static function searchText(string $name, array $alt): string
    {
        $fold = new TextFold();

        return implode("\n", array_map(
            $fold->fold(...),
            [$name, ...array_values(array_filter($alt, is_string(...)))],
        ));
    }

    /**
     * Placeholders and parameters for an `IN` list.
     *
     * @param  list<string>  $values
     * @return array{0: string, 1: array<string, string>}
     */
    private static function inList(string $prefix, array $values): array
    {
        $parameters = [];

        foreach ($values as $index => $value) {
            $parameters["{$prefix}{$index}"] = $value;
        }

        return [':' . implode(', :', array_keys($parameters)), $parameters];
    }

    /**
     * @return array<string, scalar|null>
     */
    private static function columns(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'kind' => $asset->kind->value,
            'mime' => $asset->mime,
            'size' => $asset->size,
            'name' => $asset->name,
            'file' => $asset->file,
            'width' => $asset->width,
            'height' => $asset->height,
            'orientation' => $asset->orientation,
            'hash' => $asset->hash,
            'focal_x' => $asset->focalPoint?->x,
            'focal_y' => $asset->focalPoint?->y,
            'alt' => CanonicalJson::encode((object) $asset->alt),
            'title' => CanonicalJson::encode((object) $asset->title),
            'search_text' => self::searchText($asset->name, $asset->alt),
            'revision' => $asset->revision,
            'updated_by' => $asset->updatedBy,
            'updated_at' => $asset->updatedAt,
            'copy_width' => $asset->copy?->width,
            'copy_height' => $asset->copy?->height,
            'copy_mime' => $asset->copy?->mime,
            'sample' => (int) $asset->sample,
        ];
    }

    private function table(): string
    {
        return $this->connection->table('assets');
    }
}
