<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Operations\ResourceNotFound;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use Croon\Validation\ValidationFailed;

/**
 * Creates, renames, moves, and deletes the media library's virtual folders,
 * and files assets in them. Folders nest at most `MAX_DEPTH` levels, and
 * their names are unique among their siblings, ignoring case. Deleting a
 * folder never loses anything: its assets and subfolders move up to its
 * parent (the root for a top folder), a subfolder whose name its new
 * siblings already use taking a number (`Logos (2)`). Every change takes
 * a lock first and runs in its caller's transaction (the engine's), so two
 * at once can never leave sibling names alike or a folder inside itself.
 * Who may do what is decided by the operations that call it.
 */
final readonly class AssetFolders
{
    /** Levels folders nest at most: a top folder is level 1. */
    public const int MAX_DEPTH = 3;

    public const int NAME_MAX_LENGTH = 100;

    /** Control characters, and the slashes that separate a folder's path when it is shown. */
    private const string FORBIDDEN = '/[\p{Cc}\p{Cf}\/\\\\]/u';

    public function __construct(
        private AssetFolderRepository $folders,
        private AssetRepository $assets,
        private Clock $clock,
    ) {}

    /**
     * Every folder in tree order: each one followed by its subfolders, and
     * siblings by name, ignoring case. A folder the root does not reach,
     * whose parent is gone or which sits in a cycle, shows at the top, so
     * nothing ever vanishes from the library; changing it stores it there.
     *
     * @return list<AssetFolder>
     */
    public function all(): array
    {
        $rows = $this->folders->all();
        $exists = array_column($rows, null, 'id');
        $children = [];

        foreach ($rows as $folder) {
            $children[$folder->parentId !== null && isset($exists[$folder->parentId]) ? $folder->parentId : ''][] = $folder;
        }

        foreach ($children as &$siblings) {
            usort($siblings, self::byName(...));
        }

        unset($siblings);
        $ordered = [];
        $visit = static function (AssetFolder $folder) use (&$visit, &$ordered, $children): void {
            if (isset($ordered[$folder->id])) {
                return;
            }

            $ordered[$folder->id] = $folder;

            foreach ($children[$folder->id] ?? [] as $child) {
                $visit($child);
            }
        };

        foreach ($children[''] ?? [] as $top) {
            $visit($top->parentId === null ? $top : $top->with($top->name, null, $top->updatedBy, $top->updatedAt));
        }

        // Folders in a cycle: the first by name of each comes up to the top.
        $unreached = array_filter($rows, static fn(AssetFolder $folder): bool => ! isset($ordered[$folder->id]));
        usort($unreached, self::byName(...));

        foreach ($unreached as $folder) {
            if (! isset($ordered[$folder->id])) {
                $visit($folder->with($folder->name, null, $folder->updatedBy, $folder->updatedAt));
            }
        }

        return array_values($ordered);
    }

    /**
     * The folder `$id` names when it exists; null (the root) otherwise, as
     * for an upload or a move into a folder deleted in the meantime.
     */
    public function existing(?string $id): ?string
    {
        return $id !== null && $this->find($id) !== null ? $id : null;
    }

    public function find(string $id): ?AssetFolder
    {
        return $this->byId()[$id] ?? null;
    }

    /**
     * The folders as the admin API lists them, in tree order: each with its
     * `path` of names from the top, its `depth` (1 at the top), and how
     * many assets and subfolders it holds directly.
     *
     * @return list<array{id: string, parentId: string|null, name: string, path: list<string>, depth: int, assets: int, folders: int}>
     */
    public function describe(): array
    {
        $folders = $this->all();
        $byId = array_column($folders, null, 'id');
        $counts = $this->assets->countsByFolder();
        $subfolders = array_count_values(array_filter(array_map(static fn(AssetFolder $folder): ?string => $folder->parentId, $folders), is_string(...)));

        return array_map(static function (AssetFolder $folder) use ($byId, $counts, $subfolders): array {
            $path = array_map(static fn(AssetFolder $ancestor): string => $ancestor->name, self::lineage($folder, $byId));

            return [
                'id' => $folder->id,
                'parentId' => $folder->parentId,
                'name' => $folder->name,
                'path' => $path,
                'depth' => count($path),
                'assets' => $counts[$folder->id] ?? 0,
                'folders' => $subfolders[$folder->id] ?? 0,
            ];
        }, $folders);
    }

    /**
     * The names of the folder `$id` and its ancestors, from the top down;
     * empty for the library's root or a folder that no longer exists.
     *
     * @return list<string>
     */
    public function path(?string $id): array
    {
        $byId = $this->byId();
        $folder = $id === null ? null : $byId[$id] ?? null;

        return $folder === null ? [] : array_map(static fn(AssetFolder $ancestor): string => $ancestor->name, self::lineage($folder, $byId));
    }

    /**
     * The folder at the path `$names` (from the top down, matched ignoring
     * case, as names are unique), creating the folders that are missing as
     * `create()` does; null for an empty path, the library's root.
     *
     * @param  list<string>  $names
     *
     * @throws ValidationFailed as `create()`
     */
    public function ensurePath(array $names, string $actorId): ?string
    {
        $parentId = null;

        foreach ($names as $name) {
            $found = null;

            foreach ($this->byId() as $folder) {
                if ($folder->parentId === $parentId && mb_strtolower($folder->name) === mb_strtolower(trim($name))) {
                    $found = $folder;
                }
            }

            $parentId = ($found ?? $this->create($name, $parentId, $actorId))->id;
        }

        return $parentId;
    }

    /**
     * @throws ValidationFailed `name` → `required`, `too_long`, `invalid`, `taken`; `parentId` → `unknown`, `too_deep`
     */
    public function create(string $name, ?string $parentId, string $actorId): AssetFolder
    {
        $this->folders->lock();
        $byId = $this->byId();
        $name = self::validName($name);
        $errors = [];

        if ($parentId !== null && ! isset($byId[$parentId])) {
            throw new ValidationFailed(['parentId' => 'unknown']);
        }

        if ($parentId !== null && self::depth($byId[$parentId], $byId) >= self::MAX_DEPTH) {
            $errors['parentId'] = 'too_deep';
        }

        if (self::taken($name, $parentId, null, $byId)) {
            $errors['name'] = 'taken';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $now = Timestamp::format($this->clock->now());
        $folder = new AssetFolder(Uuid::v7(), $parentId, $name, $actorId, $actorId, $now, $now);
        $this->folders->insert($folder);

        return $folder;
    }

    /**
     * @throws ValidationFailed `name` → as `create()`
     */
    public function rename(AssetFolder $folder, string $name, string $actorId): AssetFolder
    {
        $name = self::validName($name);
        $this->folders->lock();
        $byId = $this->byId();
        $folder = self::current($folder, $byId);

        if (self::taken($name, $folder->parentId, $folder->id, $byId)) {
            throw new ValidationFailed(['name' => 'taken']);
        }

        $renamed = $folder->with($name, $folder->parentId, $actorId, Timestamp::format($this->clock->now()));
        $this->folders->update($renamed);

        return $renamed;
    }

    /**
     * Puts a folder, with everything in it, inside another, or at the top
     * with null.
     *
     * @throws ValidationFailed `parentId` → `unknown`, `inside_itself`, `too_deep`; `name` → `taken`
     */
    public function move(AssetFolder $folder, ?string $parentId, string $actorId): AssetFolder
    {
        $this->folders->lock();
        $byId = $this->byId();
        $folder = self::current($folder, $byId);

        if ($parentId !== null && ! isset($byId[$parentId])) {
            throw new ValidationFailed(['parentId' => 'unknown']);
        }

        if ($parentId !== null && in_array($folder->id, array_column(self::lineage($byId[$parentId], $byId), 'id'), true)) {
            throw new ValidationFailed(['parentId' => 'inside_itself']);
        }

        $parentDepth = $parentId === null ? 0 : self::depth($byId[$parentId], $byId);

        if ($parentDepth + self::height($folder->id, $byId) > self::MAX_DEPTH) {
            throw new ValidationFailed(['parentId' => 'too_deep']);
        }

        if (self::taken($folder->name, $parentId, $folder->id, $byId)) {
            throw new ValidationFailed(['name' => 'taken']);
        }

        $moved = $folder->with($folder->name, $parentId, $actorId, Timestamp::format($this->clock->now()));
        $this->folders->update($moved);

        return $moved;
    }

    /**
     * Deletes a folder, moving its assets and subfolders up to its parent,
     * and answers how many of each moved.
     *
     * @return array{assets: int, folders: int}
     */
    public function delete(AssetFolder $folder, string $actorId): array
    {
        $this->folders->lock();
        $byId = $this->byId();
        $folder = self::current($folder, $byId);
        $assets = $this->assets->countsByFolder()[$folder->id] ?? 0;
        $now = Timestamp::format($this->clock->now());
        $siblings = array_filter($byId, static fn(AssetFolder $other): bool => $other->parentId === $folder->parentId && $other->id !== $folder->id);
        $used = array_map(static fn(AssetFolder $other): string => mb_strtolower($other->name), array_values($siblings));
        $children = array_values(array_filter($byId, static fn(AssetFolder $other): bool => $other->parentId === $folder->id));

        foreach ($children as $child) {
            $name = self::freeName($child->name, $used);
            $used[] = mb_strtolower($name);
            $this->folders->update($child->with($name, $folder->parentId, $actorId, $now));
        }

        $this->assets->moveFolderContents($folder->id, $folder->parentId);
        $this->folders->delete($folder->id);

        return ['assets' => $assets, 'folders' => count($children)];
    }

    /**
     * The folders as `all()` reads them, by ID.
     *
     * @return array<string, AssetFolder>
     */
    private function byId(): array
    {
        return array_column($this->all(), null, 'id');
    }

    /**
     * The folder as it is now that the lock is held: another change may
     * have moved, renamed, or deleted it since it was read.
     *
     * @param  array<string, AssetFolder>  $byId
     *
     * @throws ResourceNotFound
     */
    private static function current(AssetFolder $folder, array $byId): AssetFolder
    {
        return $byId[$folder->id] ?? throw new ResourceNotFound(sprintf('Asset folder "%s" does not exist.', $folder->id));
    }

    private static function byName(AssetFolder $a, AssetFolder $b): int
    {
        return [mb_strtolower($a->name), $a->id] <=> [mb_strtolower($b->name), $b->id];
    }

    /**
     * A trimmed name that may name a folder.
     *
     * @throws ValidationFailed `name` → `required`, `too_long`, `invalid`
     */
    private static function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new ValidationFailed(['name' => 'required']);
        }

        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new ValidationFailed(['name' => 'too_long']);
        }

        if (preg_match(self::FORBIDDEN, $name) !== 0) {
            throw new ValidationFailed(['name' => 'invalid']);
        }

        return $name;
    }

    /**
     * Whether another folder in `$parentId` (but `$exceptId`) has the name, ignoring case.
     *
     * @param  array<string, AssetFolder>  $byId
     */
    private static function taken(string $name, ?string $parentId, ?string $exceptId, array $byId): bool
    {
        foreach ($byId as $other) {
            if ($other->parentId === $parentId && $other->id !== $exceptId && mb_strtolower($other->name) === mb_strtolower($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$name`, or `$name (2)`, `(3)`… when the lowercase names in `$used`
     * have it, kept to the longest name.
     *
     * @param  list<string>  $used
     */
    private static function freeName(string $name, array $used): string
    {
        for ($number = 1; ; $number++) {
            $suffix = $number === 1 ? '' : " ({$number})";
            $candidate = rtrim(mb_substr($name, 0, self::NAME_MAX_LENGTH - mb_strlen($suffix))) . $suffix;

            if (! in_array(mb_strtolower($candidate), $used, true)) {
                return $candidate;
            }
        }
    }

    /**
     * The folder and its ancestors, from the top down.
     *
     * @param  array<string, AssetFolder>  $byId
     * @return list<AssetFolder>
     */
    private static function lineage(AssetFolder $folder, array $byId): array
    {
        $lineage = [$folder];

        // Bounded, so a cycle written to the database by hand cannot loop.
        while ($folder->parentId !== null && isset($byId[$folder->parentId]) && count($lineage) <= count($byId)) {
            $folder = $byId[$folder->parentId];
            array_unshift($lineage, $folder);
        }

        return $lineage;
    }

    /**
     * @param  array<string, AssetFolder>  $byId
     */
    private static function depth(AssetFolder $folder, array $byId): int
    {
        return count(self::lineage($folder, $byId));
    }

    /**
     * Levels of the folder and its deepest subfolders: 1 without any.
     *
     * @param  array<string, AssetFolder>  $byId
     */
    private static function height(string $id, array $byId, int $guard = 0): int
    {
        $height = 1;

        foreach ($byId as $child) {
            if ($child->parentId === $id && $guard < self::MAX_DEPTH * 2) {
                $height = max($height, 1 + self::height($child->id, $byId, $guard + 1));
            }
        }

        return $height;
    }
}
