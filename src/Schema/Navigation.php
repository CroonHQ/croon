<?php

declare(strict_types=1);

namespace Croon\Schema;

use Closure;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * The editorial menu: how the Content section of the panel's sidebar is
 * arranged. Its entries are folders, models, links, the media library,
 * and the forms (where a package that offers them lists their
 * submissions), two levels deep at most (a folder holds entries, never
 * folders). Every collection and singleton, and the media library, is
 * either placed or hidden (`hidden`): a schema completes its menu
 * (`completedWith`), so a new model is never lost. The forms' entry may be
 * placed or hidden too; left out, the panel shows it after the media
 * library while forms are offered. A model's, the media library's, or the
 * forms' entry may have a label and an icon of its own, which show in the
 * menu only. It is part
 * of the schema (it travels with the project's structure), kept in
 * `project.json`.
 *
 * Folders and links may show to some roles only. That arranges the menu;
 * it never grants or denies access: model entries show only to those whose
 * content scope reads the model, the media library only to those who may
 * open it, the forms only to those with the forms permission, and those
 * rules are what the server enforces.
 */
final readonly class Navigation implements JsonSerializable
{
    /** Entries in the whole menu, folders' entries included. */
    public const int MAXIMUM_ITEMS = 500;

    public const int MAXIMUM_URL_LENGTH = 2000;

    /** The media library's key, in `hidden` and wherever entries are named. */
    public const string MEDIA = 'media';

    /** The forms' key, in `hidden` and wherever entries are named. */
    public const string FORMS = 'forms';

    /**
     * The icons a folder or link may show: names of Lucide icons, which the
     * panel draws. A small set, so menus stay consistent.
     */
    public const array ICONS = [
        'folder', 'newspaper', 'file-text', 'book-open', 'image', 'camera', 'video', 'music',
        'shopping-bag', 'package', 'tag', 'users', 'user', 'calendar', 'map-pin', 'briefcase',
        'building', 'house', 'globe', 'mail', 'message-square', 'megaphone', 'star', 'heart',
        'award', 'graduation-cap', 'settings', 'layout-grid', 'link', 'external-link',
        'chevron-right', 'arrow-right', 'dot', 'minus', 'circle', 'square', 'hash', 'list', 'layers',
        'bookmark', 'inbox', 'info', 'circle-help', 'bell', 'flag', 'zap', 'rocket', 'lightbulb',
    ];

    /** Built-in role names and custom roles' UUIDs. */
    private const string ROLE_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/D';

    /**
     * Absolute `http` or `https` addresses, or paths of the panel (`/media`),
     * never protocol-relative (`//host`).
     */
    private const string URL_PATTERN = '~^(https?://[^\s/?#\\\\]+[^\s\\\\]*|/(?![/\\\\])[^\s\\\\]*)$~iD';

    /**
     * @param  list<NavigationItem>  $items
     * @param  list<string>  $hidden  IDs of models shown nowhere in the menu, `media` for the media library, and `forms` for the forms
     */
    public function __construct(
        public array $items = [],
        public array $hidden = [],
    ) {}

    /**
     * Reads a menu from decoded JSON (`project.json` or operation input).
     * With `$contentModels`, model entries must name one of those models
     * (`unknown_model`); without, as when reading the file, any model ID is
     * accepted and the schema drops those it does not have. With
     * `$roleExists`, every role must exist (`unknown_role`).
     *
     * @param  list<string>|null  $contentModels  IDs of the collections and singletons
     * @param  (Closure(string): bool)|null  $roleExists
     *
     * @throws ValidationFailed keyed by JSON path, such as `items.2.items.0.url`
     */
    public static function read(mixed $data, ?array $contentModels = null, ?Closure $roleExists = null): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ValidationFailed(['navigation' => 'invalid']);
        }

        $errors = self::unknownKeys($data, ['items', 'hidden'], '');
        $placed = [];
        $count = 0;
        $itemsData = $data['items'] ?? null;
        $items = [];

        if (! is_array($itemsData) || ! array_is_list($itemsData)) {
            $errors['items'] = $itemsData === null ? 'required' : 'invalid';
        } else {
            $items = self::readItems($itemsData, 'items', 1, $contentModels, $roleExists, $placed, $count, $errors);
        }

        $hiddenData = array_key_exists('hidden', $data) ? $data['hidden'] : [];
        $hidden = [];

        if (! is_array($hiddenData) || ! array_is_list($hiddenData)) {
            $errors['hidden'] = 'invalid';
        } else {
            foreach ($hiddenData as $index => $modelId) {
                $code = $modelId === self::MEDIA || $modelId === self::FORMS
                    ? (isset($placed[$modelId]) ? 'duplicate' : null)
                    : self::modelError($modelId, $contentModels, $placed);

                if ($code !== null) {
                    $errors["hidden.{$index}"] = $code;
                } elseif (is_string($modelId)) {
                    $placed[$modelId] = true;
                    $hidden[] = $modelId;
                }
            }
        }

        if ($count > self::MAXIMUM_ITEMS) {
            $errors['items'] ??= 'too_many';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($items, $hidden);
    }

    /**
     * Gives every folder and link of decoded menu input that has no `id` a
     * new one, so clients can add them without making up IDs.
     */
    public static function withGeneratedIds(mixed $data): mixed
    {
        if (! is_array($data) || ! is_array($data['items'] ?? null)) {
            return $data;
        }

        $data['items'] = self::generateIds($data['items']);

        return $data;
    }

    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private static function generateIds(array $items): array
    {
        return array_map(static function (mixed $item): mixed {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, [NavigationItemKind::Folder->value, NavigationItemKind::Link->value], true)) {
                return $item;
            }

            if (is_array($item['items'] ?? null)) {
                $item['items'] = self::generateIds($item['items']);
            }

            return array_key_exists('id', $item) ? $item : ['id' => Ids::navigationItem()] + $item;
        }, $items);
    }

    /**
     * Whether the menu holds nothing at all, as when `project.json` has none.
     */
    public function isEmpty(): bool
    {
        return $this->items === [] && $this->hidden === [];
    }

    /**
     * Whether the menu is the one a schema without a menu gets: the media
     * library, then every collection and singleton in `$contentModels`
     * order, nothing hidden. `project.json` then leaves the menu out, and
     * the schema hashes as it did before menus existed.
     *
     * @param  list<string>  $contentModels
     */
    public function isDefaultFor(array $contentModels): bool
    {
        return $this->toArray() === (new self())->completedWith($contentModels)->toArray();
    }

    /**
     * The same menu without the models `$contentModels` does not list, as
     * when a model is deleted: its entry goes, and the rest stays.
     *
     * @param  list<string>  $contentModels
     */
    public function within(array $contentModels): self
    {
        $known = array_fill_keys([...$contentModels, self::MEDIA, self::FORMS], true);

        return new self(
            self::itemsWithin($this->items, $known),
            array_values(array_filter($this->hidden, static fn(string $id): bool => isset($known[$id]))),
        );
    }

    /**
     * The same menu with everything it neither places nor hides added: the
     * media library, and then each model of `$contentModels` at the end, in
     * that order. The media library takes the place of the first top-level
     * link to exactly `/media` shown to everyone, which menus made before it
     * had an entry used, so the sidebar does not show it twice; without one,
     * it goes first, as it always was. Links in folders stay: a folder may
     * show to some roles only, and the media library shows to everyone who
     * may open it. A menu read from an older file or a new
     * model thus never leaves anything out of the sidebar.
     *
     * @param  list<string>  $contentModels
     */
    public function completedWith(array $contentModels): self
    {
        $placed = array_fill_keys($this->hidden, true);

        foreach ($this->items as $item) {
            foreach ([$item, ...$item->items] as $entry) {
                if ($entry->kind === NavigationItemKind::Model || $entry->kind === NavigationItemKind::Media) {
                    $placed[$entry->id] = true;
                }
            }
        }

        $items = $this->items;

        if (! isset($placed[self::MEDIA])) {
            $link = self::firstMediaLink($items);

            if ($link === null) {
                array_unshift($items, NavigationItem::media());
            } else {
                array_splice($items, $link, 1, [NavigationItem::media()]);
            }
        }

        foreach ($contentModels as $id) {
            if (! isset($placed[$id])) {
                $items[] = NavigationItem::model($id);
            }
        }

        return new self($items, $this->hidden);
    }

    /**
     * The index of the first top-level link to exactly `/media` shown to
     * everyone, or null.
     *
     * @param  list<NavigationItem>  $items
     */
    private static function firstMediaLink(array $items): ?int
    {
        foreach ($items as $index => $item) {
            if ($item->kind === NavigationItemKind::Link && $item->url === '/' . self::MEDIA && $item->roles === []) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Every role a folder or link names.
     *
     * @return list<string>
     */
    public function roles(): array
    {
        $roles = [];

        foreach ($this->items as $item) {
            foreach ([$item, ...$item->items] as $entry) {
                array_push($roles, ...$entry->roles);
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * The menu as a person with `$role` sees it: folders and links for their
     * role, models they read (`$reads`), the media library when they may
     * open it (`$seesMedia`), the forms when they may read them
     * (`$seesForms`), and folders with something left in them.
     * What sits in a folder for other roles is not theirs to see; those who
     * may still open it by its address. Roles are left out; `hidden` holds
     * `forms` when the menu hides the forms or places them where this
     * person does not see them, so the panel does not show them after the
     * media library.
     *
     * @param  Closure(string): bool  $reads
     * @return array{items: list<array<string, mixed>>, hidden?: list<string>}
     */
    public function visibleTo(string $role, Closure $reads, bool $seesMedia, bool $seesForms): array
    {
        $items = [];

        foreach ($this->items as $item) {
            $visible = self::visibleItem($item, $role, $reads, $seesMedia, $seesForms);

            if ($visible !== null) {
                $items[] = $visible;
            }
        }

        // Forms the menu hides, or places where this person does not see them, are not the panel's to add.
        $placesForms = in_array(self::FORMS, $this->hidden, true) || self::holdsForms($this->items);

        return $placesForms && ! self::showsForms($items) ? ['items' => $items, 'hidden' => [self::FORMS]] : ['items' => $items];
    }

    /**
     * @return array{items: list<array<string, mixed>>, hidden?: list<string>}
     */
    public function toArray(): array
    {
        $navigation = ['items' => array_map(static fn(NavigationItem $item): array => $item->toArray(), $this->items)];

        if ($this->hidden !== []) {
            $navigation['hidden'] = $this->hidden;
        }

        return $navigation;
    }

    /**
     * @return array{items: list<array<string, mixed>>, hidden?: list<string>}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Whether `$items`, or a folder among them, place the forms.
     *
     * @param  list<NavigationItem>  $items
     */
    private static function holdsForms(array $items): bool
    {
        foreach ($items as $item) {
            if ($item->kind === NavigationItemKind::Forms || self::holdsForms($item->items)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether visible entries (`visibleTo()`'s), or a folder among them, show the forms.
     *
     * @param  list<array<mixed>>  $items
     */
    private static function showsForms(array $items): bool
    {
        foreach ($items as $item) {
            $children = $item['items'] ?? [];

            if (($item['kind'] ?? null) === NavigationItemKind::Forms->value || (is_array($children) && self::showsForms(array_values(array_filter($children, is_array(...)))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Closure(string): bool  $reads
     * @return array<string, mixed>|null
     */
    private static function visibleItem(NavigationItem $item, string $role, Closure $reads, bool $seesMedia, bool $seesForms): ?array
    {
        if ($item->kind === NavigationItemKind::Model) {
            return $reads($item->id) ? $item->toArray() : null;
        }

        if ($item->kind === NavigationItemKind::Media) {
            return $seesMedia ? $item->toArray() : null;
        }

        if ($item->kind === NavigationItemKind::Forms) {
            return $seesForms ? $item->toArray() : null;
        }

        if (! $item->showsTo($role)) {
            return null;
        }

        $visible = $item->toArray();
        unset($visible['roles']);

        if ($item->kind === NavigationItemKind::Link) {
            return $visible;
        }

        $visible['items'] = array_values(array_filter(array_map(
            static fn(NavigationItem $child): ?array => self::visibleItem($child, $role, $reads, $seesMedia, $seesForms),
            $item->items,
        )));

        return $visible['items'] === [] ? null : $visible;
    }

    /**
     * @param  list<NavigationItem>  $items
     * @param  array<string, true>  $known
     * @return list<NavigationItem>
     */
    private static function itemsWithin(array $items, array $known): array
    {
        $kept = [];

        foreach ($items as $item) {
            if ($item->kind === NavigationItemKind::Model && ! isset($known[$item->id])) {
                continue;
            }

            $kept[] = $item->kind === NavigationItemKind::Folder ? $item->withItems(self::itemsWithin($item->items, $known)) : $item;
        }

        return $kept;
    }

    /**
     * @param  list<mixed>  $data
     * @param  int  $level  1 for the top of the menu, 2 inside a folder
     * @param  list<string>|null  $contentModels
     * @param  (Closure(string): bool)|null  $roleExists
     * @param  array<string, true>  $placed  model and item IDs seen so far
     * @param  array<string, string>  $errors
     * @return list<NavigationItem>
     */
    private static function readItems(array $data, string $path, int $level, ?array $contentModels, ?Closure $roleExists, array &$placed, int &$count, array &$errors): array
    {
        $items = [];

        foreach ($data as $index => $entry) {
            $count++;
            $key = "{$path}.{$index}";

            if (! is_array($entry)) {
                $errors[$key] = 'invalid';

                continue;
            }

            $kind = NavigationItemKind::tryFrom(is_string($entry['kind'] ?? null) ? $entry['kind'] : '');

            if ($kind === null) {
                $errors["{$key}.kind"] = array_key_exists('kind', $entry) ? 'invalid' : 'required';

                continue;
            }

            // Two levels at most: a folder holds models, links, and the media library.
            if ($kind === NavigationItemKind::Folder && $level > 1) {
                $errors["{$key}.kind"] = 'too_deep';

                continue;
            }

            $item = match ($kind) {
                NavigationItemKind::Model => self::readModel($entry, $key, $contentModels, $placed, $errors),
                NavigationItemKind::Media => self::readFixed($entry, NavigationItem::media(...), self::MEDIA, $key, $placed, $errors),
                NavigationItemKind::Forms => self::readFixed($entry, NavigationItem::forms(...), self::FORMS, $key, $placed, $errors),
                default => self::readEntry($entry, $kind, $key, $level, $contentModels, $roleExists, $placed, $count, $errors),
            };

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * A model's entry: its model, once, and optionally a label and an icon
     * of its own.
     *
     * @param  array<mixed>  $entry
     * @param  list<string>|null  $contentModels
     * @param  array<string, true>  $placed
     * @param  array<string, string>  $errors
     */
    private static function readModel(array $entry, string $key, ?array $contentModels, array &$placed, array &$errors): ?NavigationItem
    {
        $before = count($errors);
        $errors += self::unknownKeys($entry, ['kind', 'model', 'label', 'icon'], "{$key}.");
        $label = self::readOwnLabel($entry, $key, $errors);
        $icon = self::readIcon($entry, $key, $errors);
        $modelId = $entry['model'] ?? null;
        $code = self::modelError($modelId, $contentModels, $placed);

        if ($code !== null) {
            $errors["{$key}.model"] = $code;

            return null;
        }

        assert(is_string($modelId));
        $placed[$modelId] = true;

        return count($errors) === $before ? NavigationItem::model($modelId, $label, $icon) : null;
    }

    /**
     * The media library's or the forms' entry (keyed `$fixedKey`): its kind,
     * once, and optionally a label and an icon of its own.
     *
     * @param  array<mixed>  $entry
     * @param  Closure(string, string|null): NavigationItem  $make
     * @param  array<string, true>  $placed
     * @param  array<string, string>  $errors
     */
    private static function readFixed(array $entry, Closure $make, string $fixedKey, string $key, array &$placed, array &$errors): ?NavigationItem
    {
        $before = count($errors);
        $errors += self::unknownKeys($entry, ['kind', 'label', 'icon'], "{$key}.");
        $label = self::readOwnLabel($entry, $key, $errors);
        $icon = self::readIcon($entry, $key, $errors);

        if (isset($placed[$fixedKey])) {
            $errors["{$key}.kind"] = 'duplicate';

            return null;
        }

        $placed[$fixedKey] = true;

        return count($errors) === $before ? $make($label, $icon) : null;
    }

    /**
     * The optional `label` of a model's or the media library's entry,
     * trimmed, or an empty string without one. When given, it is checked as
     * a folder's label is: it may not be empty.
     *
     * @param  array<mixed>  $entry
     * @param  array<string, string>  $errors
     */
    private static function readOwnLabel(array $entry, string $key, array &$errors): string
    {
        if (! array_key_exists('label', $entry)) {
            return '';
        }

        $label = is_string($entry['label']) ? trim($entry['label']) : null;
        $code = self::labelError($label, true);

        if ($code !== null) {
            $errors["{$key}.label"] = $code;
        }

        return $label ?? '';
    }

    /**
     * An entry's optional `icon`, one of `ICONS`; null without one. It may
     * be left out, but not set to null.
     *
     * @param  array<mixed>  $entry
     * @param  array<string, string>  $errors
     */
    private static function readIcon(array $entry, string $key, array &$errors): ?string
    {
        if (! array_key_exists('icon', $entry)) {
            return null;
        }

        $icon = $entry['icon'];

        if (! is_string($icon) || ! in_array($icon, self::ICONS, true)) {
            $errors["{$key}.icon"] = 'invalid';

            return null;
        }

        return $icon;
    }

    /**
     * Why a label is refused, or null: required, at most as long as a
     * model's label, and one line of visible text (no control, invisible,
     * or direction characters). `$label` is null when it was not a string.
     */
    private static function labelError(?string $label, bool $given): ?string
    {
        return match (true) {
            $label === null => $given ? 'invalid' : 'required',
            $label === '' => 'required',
            mb_strlen($label) > SchemaReader::MAXIMUM_LABEL_LENGTH => 'too_long',
            preg_match('/\p{C}/u', $label) !== 0 => 'invalid',
            default => null,
        };
    }

    /**
     * A folder or a link.
     *
     * @param  array<mixed>  $entry
     * @param  list<string>|null  $contentModels
     * @param  (Closure(string): bool)|null  $roleExists
     * @param  array<string, true>  $placed
     * @param  array<string, string>  $errors
     */
    private static function readEntry(array $entry, NavigationItemKind $kind, string $key, int $level, ?array $contentModels, ?Closure $roleExists, array &$placed, int &$count, array &$errors): ?NavigationItem
    {
        $folder = $kind === NavigationItemKind::Folder;
        $before = count($errors);
        $errors += self::unknownKeys($entry, $folder ? ['id', 'kind', 'label', 'icon', 'collapsed', 'roles', 'items'] : ['id', 'kind', 'label', 'icon', 'url', 'roles'], "{$key}.");

        $id = $entry['id'] ?? null;

        if (! is_string($id) || preg_match(Ids::NAVIGATION_PATTERN, $id) !== 1) {
            $errors["{$key}.id"] = $id === null ? 'required' : 'invalid';
        } elseif (isset($placed[$id])) {
            $errors["{$key}.id"] = 'duplicate';
        } else {
            $placed[$id] = true;
        }

        $label = is_string($entry['label'] ?? null) ? trim($entry['label']) : null;
        $labelCode = self::labelError($label, array_key_exists('label', $entry));

        if ($labelCode !== null) {
            $errors["{$key}.label"] = $labelCode;
        }

        $icon = self::readIcon($entry, $key, $errors);

        $roles = self::readRoles($entry, $key, $roleExists, $errors);

        if ($folder) {
            $collapsed = array_key_exists('collapsed', $entry) ? $entry['collapsed'] : false;
            $itemsData = $entry['items'] ?? [];

            if (! is_bool($collapsed)) {
                $errors["{$key}.collapsed"] = 'invalid';
            }

            if (! is_array($itemsData) || ! array_is_list($itemsData)) {
                $errors["{$key}.items"] = 'invalid';
                $itemsData = [];
            }

            $items = self::readItems($itemsData, "{$key}.items", $level + 1, $contentModels, $roleExists, $placed, $count, $errors);

            return count($errors) === $before && is_string($id) && is_string($label)
                ? NavigationItem::folder($id, $label, $icon, $collapsed === true, $roles, $items)
                : null;
        }

        $url = is_string($entry['url'] ?? null) ? trim($entry['url']) : null;

        if ($url === null || $url === '') {
            $errors["{$key}.url"] = $url === null && array_key_exists('url', $entry) ? 'invalid' : 'required';
        } elseif (strlen($url) > self::MAXIMUM_URL_LENGTH) {
            $errors["{$key}.url"] = 'too_long';
        } elseif (preg_match(self::URL_PATTERN, $url) !== 1 || preg_match('/\p{C}/u', $url) !== 0) {
            $errors["{$key}.url"] = 'unsafe';
        }

        return count($errors) === $before && is_string($id) && is_string($label) && is_string($url)
            ? NavigationItem::link($id, $label, $url, $icon, $roles)
            : null;
    }

    /**
     * Distinct role IDs; with `$roleExists`, of roles that exist.
     *
     * @param  array<mixed>  $entry
     * @param  (Closure(string): bool)|null  $roleExists
     * @param  array<string, string>  $errors
     * @return list<string>
     */
    private static function readRoles(array $entry, string $key, ?Closure $roleExists, array &$errors): array
    {
        $roles = array_key_exists('roles', $entry) ? $entry['roles'] : [];

        if (! is_array($roles) || ! array_is_list($roles)) {
            $errors["{$key}.roles"] = 'invalid';

            return [];
        }

        $valid = [];

        foreach ($roles as $index => $role) {
            if (! is_string($role) || preg_match(self::ROLE_PATTERN, $role) !== 1) {
                $errors["{$key}.roles.{$index}"] = 'invalid';
            } elseif (in_array($role, $valid, true)) {
                $errors["{$key}.roles.{$index}"] = 'duplicate';
            } elseif ($roleExists !== null && ! $roleExists($role)) {
                $errors["{$key}.roles.{$index}"] = 'unknown_role';
            } else {
                $valid[] = $role;
            }
        }

        return $valid;
    }

    /**
     * Why `$modelId` cannot be placed or hidden, or null when it can.
     *
     * @param  list<string>|null  $contentModels
     * @param  array<string, true>  $placed
     */
    private static function modelError(mixed $modelId, ?array $contentModels, array $placed): ?string
    {
        return match (true) {
            ! is_string($modelId) => $modelId === null ? 'required' : 'invalid',
            preg_match(Ids::MODEL_PATTERN, $modelId) !== 1 => 'invalid',
            $contentModels !== null && ! in_array($modelId, $contentModels, true) => 'unknown_model',
            isset($placed[$modelId]) => 'duplicate',
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $known
     * @return array<string, string>
     */
    private static function unknownKeys(array $data, array $known, string $prefix): array
    {
        $errors = [];

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $known, true)) {
                $errors[$prefix . $key] = 'unknown';
            }
        }

        return $errors;
    }
}
