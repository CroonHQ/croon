<?php

declare(strict_types=1);

namespace Croon\Schema;

use JsonSerializable;

/**
 * One entry of the editorial menu. A folder has an ID, a label, an optional
 * icon, whether it starts collapsed, the roles it shows to (none for
 * everyone), and its entries; a link has an ID, a label, an optional icon,
 * a URL, and roles; a model entry names its model, whose label and icon the
 * panel shows unless the entry has a label or an icon of its own (such as
 * "Pages" for the model "Page"); the media library's entry is its kind, and
 * may have a label and an icon of its own too.
 */
final readonly class NavigationItem implements JsonSerializable
{
    /**
     * @param  string  $id  the folder's or link's ID (`n_…`), the model's ID for a model entry, or `media`
     * @param  string  $label  a folder's or link's label; a model's or the media library's own, or empty for none
     * @param  list<string>  $roles  role IDs the folder or link shows to; empty for everyone
     * @param  list<NavigationItem>  $items  a folder's entries: models and links
     */
    private function __construct(
        public NavigationItemKind $kind,
        public string $id,
        public string $label = '',
        public ?string $icon = null,
        public string $url = '',
        public bool $collapsed = false,
        public array $roles = [],
        public array $items = [],
    ) {}

    /**
     * @param  list<string>  $roles
     * @param  list<NavigationItem>  $items
     */
    public static function folder(string $id, string $label, ?string $icon = null, bool $collapsed = false, array $roles = [], array $items = []): self
    {
        return new self(NavigationItemKind::Folder, $id, $label, $icon, collapsed: $collapsed, roles: $roles, items: $items);
    }

    /**
     * @param  string  $label  the entry's own label, shown instead of the model's; empty for the model's
     * @param  string|null  $icon  the entry's own icon (`Navigation::ICONS`); null for its kind's
     */
    public static function model(string $modelId, string $label = '', ?string $icon = null): self
    {
        return new self(NavigationItemKind::Model, $modelId, $label, $icon);
    }

    /**
     * The media library's entry, keyed `media` (`Navigation::MEDIA`).
     *
     * @param  string  $label  the entry's own label; empty for the panel's name of the media library
     * @param  string|null  $icon  the entry's own icon (`Navigation::ICONS`); null for the library's
     */
    public static function media(string $label = '', ?string $icon = null): self
    {
        return new self(NavigationItemKind::Media, Navigation::MEDIA, $label, $icon);
    }

    /**
     * The forms' entry, keyed `forms` (`Navigation::FORMS`): the screen
     * where the package that offers forms lists their submissions.
     *
     * @param  string  $label  the entry's own label; empty for the panel's name of the forms
     * @param  string|null  $icon  the entry's own icon (`Navigation::ICONS`); null for its kind's
     */
    public static function forms(string $label = '', ?string $icon = null): self
    {
        return new self(NavigationItemKind::Forms, Navigation::FORMS, $label, $icon);
    }

    /**
     * @param  list<string>  $roles
     */
    public static function link(string $id, string $label, string $url, ?string $icon = null, array $roles = []): self
    {
        return new self(NavigationItemKind::Link, $id, $label, $icon, $url, roles: $roles);
    }

    /**
     * @param  list<NavigationItem>  $items
     */
    public function withItems(array $items): self
    {
        return new self($this->kind, $this->id, $this->label, $this->icon, $this->url, $this->collapsed, $this->roles, $items);
    }

    /**
     * Whether a person with `$role` sees it, its entries aside: folders and
     * links without roles show to everyone.
     */
    public function showsTo(string $role): bool
    {
        return $this->roles === [] || in_array($role, $this->roles, true);
    }

    /**
     * Canonical form: keys in a fixed order, and `icon`, `roles`, and a
     * model's or the media library's `label` and `icon` only when set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->kind === NavigationItemKind::Model || $this->kind === NavigationItemKind::Media || $this->kind === NavigationItemKind::Forms) {
            $entry = $this->kind === NavigationItemKind::Model
                ? ['kind' => $this->kind->value, 'model' => $this->id]
                : ['kind' => $this->kind->value];

            $entry += $this->label === '' ? [] : ['label' => $this->label];

            return $this->icon === null ? $entry : $entry + ['icon' => $this->icon];
        }

        $item = ['id' => $this->id, 'kind' => $this->kind->value, 'label' => $this->label];

        if ($this->icon !== null) {
            $item['icon'] = $this->icon;
        }

        if ($this->kind === NavigationItemKind::Folder) {
            $item['collapsed'] = $this->collapsed;
        } else {
            $item['url'] = $this->url;
        }

        if ($this->roles !== []) {
            $item['roles'] = $this->roles;
        }

        if ($this->kind === NavigationItemKind::Folder) {
            $item['items'] = array_map(static fn(NavigationItem $child): array => $child->toArray(), $this->items);
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
