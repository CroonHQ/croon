import type { ContentScope } from '../auth/access'
import { allows } from '../auth/access'

/**
 * The editorial menu, as `project.json` and `schema.get` hold it: see
 * https://croon.dev/docs/models › The editorial menu. Folders hold models, links, the media
 * library, and the forms, never folders. Folders and links may show to
 * some roles only (`roles`, absent for everyone); model entries show to
 * those who read the model, the media library to those who may open it,
 * and the forms to those who manage them. A model's, the media library's,
 * or the forms' entry may have a `label` and an `icon` of its own, which
 * show in the menu only.
 */
export interface MenuFolder {
  id: string
  kind: 'folder'
  label: string
  icon?: string
  collapsed: boolean
  roles?: string[]
  items: MenuEntry[]
}

export interface MenuModel {
  kind: 'model'
  model: string
  /** Names the entry instead of the model's label, such as "Pages" for "Page". */
  label?: string
  /** Shows instead of the icon of the model's kind (`MENU_ICONS`). */
  icon?: string
}

/** The media library, which the menu places like a model. */
export interface MenuMedia {
  kind: 'media'
  /** Names the entry instead of the panel's name for the media library. */
  label?: string
  /** Shows instead of the media library's icon (`MENU_ICONS`). */
  icon?: string
}

/**
 * The forms, where a package that offers them (Pro) lists their
 * submissions: placed like the media library, or left out, when the panel
 * shows it after the media library (`withFormsEntry`).
 */
export interface MenuForms {
  kind: 'forms'
  /** Names the entry instead of the panel's name for the forms. */
  label?: string
  /** Shows instead of the forms' icon (`MENU_ICONS`). */
  icon?: string
}

export interface MenuLink {
  id: string
  kind: 'link'
  label: string
  icon?: string
  url: string
  roles?: string[]
}

/** What a folder holds. */
export type MenuEntry = MenuModel | MenuLink | MenuMedia | MenuForms

/** An entry the menu places or hides, never deletes: a model, the media library, or the forms. */
export type PlaceableEntry = MenuModel | MenuMedia | MenuForms

export type MenuItem = MenuFolder | MenuEntry

export interface Navigation {
  items: MenuItem[]
  /** Models, the media library (`media`), and the forms (`forms`), shown nowhere in the menu. */
  hidden?: string[]
}

/** The key of the media library's entry, as `hidden` names it. */
export const MEDIA_KEY = 'media'

/** The key of the forms' entry, as `hidden` names it. */
export const FORMS_KEY = 'forms'

/**
 * The menu as one person sees it (`navigation.get`): the entries for their
 * role and access, and `hidden` holding `forms` when the menu hides the
 * forms, so the panel does not show them after the media library.
 */
export interface VisibleMenu {
  items: MenuItem[]
  hidden?: string[]
}

/** Where an entry sits in the editor: the top of the menu, a folder, or Hidden. */
export type MenuPlace = { kind: 'top' } | { kind: 'folder'; id: string } | { kind: 'hidden' }

/** The role a menu is seen as: its ID, permissions, and content scope. */
export interface MenuViewer {
  id: string
  permissions: readonly string[]
  scope: ContentScope
}

/** An entry's key: a model entry's model ID, `media`, `forms`, or a folder's or link's own ID. */
export function keyOf(item: MenuItem): string {
  if (item.kind === 'model') return item.model
  if (item.kind === 'media') return MEDIA_KEY
  if (item.kind === 'forms') return FORMS_KEY

  return item.id
}

/** Whether `entry` is one the menu places or hides, never deletes. */
export function isPlaceableEntry(entry: MenuItem): entry is PlaceableEntry {
  return entry.kind === 'model' || entry.kind === 'media' || entry.kind === 'forms'
}

/** Whether `key` names an entry the menu places or hides: a model, the media library, or the forms. */
function isPlaceable(key: string): boolean {
  return key === MEDIA_KEY || key === FORMS_KEY || key.startsWith('m_')
}

/** The entry of a model, the media library, or the forms, by its key. */
function placeableEntry(key: string): PlaceableEntry {
  if (key === MEDIA_KEY) return { kind: 'media' }

  return key === FORMS_KEY ? { kind: 'forms' } : { kind: 'model', model: key }
}

/** A new folder or link ID in the server's format (`n_` and 12 characters). */
export function newItemId(random: Pick<Crypto, 'getRandomValues'> = crypto): string {
  const alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789'
  const bytes = random.getRandomValues(new Uint8Array(12))

  return `n_${Array.from(bytes, (byte) => alphabet[byte % alphabet.length]).join('')}`
}

/**
 * Whether `url` is one a link may open: an absolute `http` or `https`
 * address, or a path of the panel such as `/media`; never `javascript:`,
 * `data:`, nor a protocol-relative `//host`. The server checks it again.
 */
export function isSafeUrl(url: string): boolean {
  const pattern = /^(https?:\/\/[^\s/?#\\]+[^\s\\]*|\/(?![/\\])[^\s\\]*)$/i

  // Invisible and control characters could disguise where a link goes.
  return url.length <= 2000 && pattern.test(url) && !/\p{C}/u.test(url)
}

/** Whether a label is one line of visible text: no control, invisible, or direction characters. */
export function isPlainLabel(label: string): boolean {
  return !/\p{C}/u.test(label)
}

/** Whether a link leaves the panel: absolute addresses open in a new tab. */
export function isExternal(url: string): boolean {
  return /^https?:\/\//i.test(url)
}

/** The page the panel shows, as the sidebar compares it with its entries. */
export interface CurrentPage {
  /** The route's name, such as `records` or `media`. */
  name: string
  path: string
  /** The API name of the model the page belongs to, if any. */
  model?: string
}

/**
 * Whether `entry` opens `page`: a model its record list and records, the
 * media library its screen, the forms the routes of `formsRoutes` (their
 * screen and those below it, such as one form), and a link to a panel
 * path that path. `apiKeyOf` gives a model's API name by its ID.
 */
export function isCurrentEntry(
  entry: MenuEntry,
  page: CurrentPage,
  apiKeyOf: (id: string) => string | undefined,
  formsRoutes: readonly string[] = [],
): boolean {
  if (entry.kind === 'media') return page.name === 'media'
  if (entry.kind === 'forms') return formsRoutes.includes(page.name)
  if (entry.kind === 'link') return !isExternal(entry.url) && page.path === entry.url

  return (
    page.name.startsWith('record') &&
    page.model !== undefined &&
    page.model === apiKeyOf(entry.model)
  )
}

/** Keys of the models, the media library, and the forms the menu places or hides, in folders included. */
function placedKeys(navigation: {
  items: readonly MenuItem[]
  hidden?: readonly string[]
}): Set<string> {
  const placed = new Set<string>(navigation.hidden ?? [])

  for (const item of navigation.items) {
    for (const entry of item.kind === 'folder' ? item.items : [item]) {
      if (isPlaceableEntry(entry)) placed.add(keyOf(entry))
    }
  }

  return placed
}

/**
 * The menu with what it neither places nor hides added, as the server adds
 * it: the media library first, and the models of `models` at the end.
 */
export function completeMenu(navigation: Navigation, models: readonly string[]): Navigation {
  const placed = placedKeys(navigation)
  const missing = models
    .filter((id) => !placed.has(id))
    .map((model): MenuModel => ({ kind: 'model', model }))

  if (placed.has(MEDIA_KEY) && missing.length === 0) return navigation

  return {
    ...navigation,
    items: [
      ...(placed.has(MEDIA_KEY) ? [] : [{ kind: 'media' } as const]),
      ...navigation.items,
      ...missing,
    ],
  }
}

/**
 * The menu with the forms' entry where the panel shows it when the menu
 * neither places nor hides it: right after the media library at the top,
 * or first. The sidebar and the menu editor both place it so, for those
 * who manage forms while a package offers them.
 */
export function withFormsEntry<T extends { items: MenuItem[]; hidden?: string[] }>(menu: T): T {
  if (placedKeys(menu).has(FORMS_KEY)) return menu

  const items = [...menu.items]
  items.splice(items.findIndex((item) => item.kind === 'media') + 1, 0, { kind: 'forms' })

  return { ...menu, items }
}

/** Where the entry with `key` is. */
export function placeOf(navigation: Navigation, key: string): MenuPlace | undefined {
  if (navigation.items.some((item) => keyOf(item) === key)) return { kind: 'top' }

  for (const item of navigation.items) {
    if (item.kind === 'folder' && item.items.some((entry) => keyOf(entry) === key)) {
      return { kind: 'folder', id: item.id }
    }
  }

  return (navigation.hidden ?? []).includes(key) ? { kind: 'hidden' } : undefined
}

/** Keys of the entries that share the entry's place, in order: those it moves among. */
export function siblingsOf(navigation: Navigation, key: string): string[] {
  const place = placeOf(navigation, key)

  if (place?.kind === 'top') return navigation.items.map(keyOf)
  if (place?.kind === 'folder') {
    const folder = navigation.items.find(
      (item): item is MenuFolder => item.kind === 'folder' && item.id === place.id,
    )

    return folder?.items.map(keyOf) ?? []
  }

  return []
}

/**
 * Whether the entry with `key` may go to `place`: folders stay at the top,
 * links in the menu; models, the media library, and the forms go anywhere.
 */
export function canPlace(navigation: Navigation, key: string, place: MenuPlace): boolean {
  const item = findItem(navigation, key)
  const kind = item?.kind ?? (isPlaceable(key) ? placeableEntry(key).kind : undefined)
  const exists =
    place.kind !== 'folder' ||
    navigation.items.some((entry) => entry.kind === 'folder' && entry.id === place.id)

  if (kind === undefined || !exists) return false
  if (kind === 'folder') return place.kind === 'top'
  if (kind === 'link') return place.kind === 'top' || place.kind === 'folder'

  return true
}

/**
 * A copy of the menu with the entry `key` moved to `index` of `place` (past
 * the end appends); a move that `canPlace` refuses changes nothing.
 */
export function moveTo(
  navigation: Navigation,
  key: string,
  place: MenuPlace,
  index: number,
): Navigation {
  if (!canPlace(navigation, key, place)) return navigation

  const item = findItem(navigation, key) ?? placeableEntry(key)
  const without = removeKey(navigation, key)
  const at = (list: readonly string[] | readonly MenuItem[]): number =>
    Math.max(0, Math.min(index, list.length))

  switch (place.kind) {
    case 'top': {
      const items = [...without.items]
      items.splice(at(items), 0, item)

      return { ...without, items }
    }
    case 'folder':
      return {
        ...without,
        items: without.items.map((entry) => {
          if (entry.kind !== 'folder' || entry.id !== place.id || item.kind === 'folder') {
            return entry
          }

          const items = [...entry.items]
          items.splice(at(items), 0, item)

          return { ...entry, items }
        }),
      }
    case 'hidden': {
      const hidden = [...(without.hidden ?? [])]
      hidden.splice(at(hidden), 0, key)

      return { ...without, hidden }
    }
  }
}

/**
 * A copy of the menu without the folder or link `key`: a link goes, and so
 * does a folder with its links, while its models, the media library, and
 * the forms move to the end of the menu.
 */
export function deleteItem(navigation: Navigation, key: string): Navigation {
  const item = findItem(navigation, key)
  const kept = item?.kind === 'folder' ? item.items.filter((entry) => entry.kind !== 'link') : []
  const without = removeKey(navigation, key)

  return { ...without, items: [...without.items, ...kept] }
}

/** A copy of the menu without the entry `key`, wherever it is (a folder goes with what it holds). */
export function removeKey(navigation: Navigation, key: string): Navigation {
  const hidden = (navigation.hidden ?? []).filter((id) => id !== key)

  return {
    items: navigation.items
      .filter((item) => keyOf(item) !== key)
      .map((item) =>
        item.kind === 'folder'
          ? { ...item, items: item.items.filter((entry) => keyOf(entry) !== key) }
          : item,
      ),
    ...(hidden.length > 0 ? { hidden } : {}),
  }
}

/** A copy of the menu with the folder or link `key` replaced by `item`, or `item` added at the top. */
export function putItem(navigation: Navigation, item: MenuFolder | MenuLink): Navigation {
  if (!findItem(navigation, item.id)) return { ...navigation, items: [...navigation.items, item] }

  return {
    ...navigation,
    items: navigation.items.map((entry) => {
      if (entry.kind === 'folder' && entry.id === item.id && item.kind === 'folder') {
        return { ...item, items: entry.items }
      }

      if (entry.kind === 'folder') {
        return {
          ...entry,
          items: entry.items.map((child) =>
            child.kind === 'link' && child.id === item.id && item.kind === 'link' ? item : child,
          ),
        }
      }

      return entry.kind === 'link' && entry.id === item.id ? item : entry
    }),
  }
}

/** What a model's, the media library's, or the forms' entry shows of its own: empty for its defaults. */
export interface EntryLook {
  label: string
  icon: string
}

/**
 * A copy of the menu with the entry of the model, media library, or forms
 * `key` showing `look`: its label (trimmed) and icon, each back to the
 * entry's own when empty. Only entries in the menu have them; Hidden lists
 * keys alone.
 */
export function editEntry(navigation: Navigation, key: string, look: EntryLook): Navigation {
  const label = look.label.trim()
  const edit = (entry: MenuEntry): MenuEntry => {
    if (!isPlaceableEntry(entry) || keyOf(entry) !== key) return entry

    const copy = { ...entry }
    delete copy.label
    delete copy.icon

    return { ...copy, ...(label ? { label } : {}), ...(look.icon ? { icon: look.icon } : {}) }
  }

  return {
    ...navigation,
    items: navigation.items.map((item) =>
      item.kind === 'folder' ? { ...item, items: item.items.map(edit) } : edit(item),
    ),
  }
}

/** The entry of the model, media library, or forms `key` in a menu, in a folder or not. */
function placedEntry(
  menu: { items: readonly MenuItem[] },
  key: string,
): PlaceableEntry | undefined {
  for (const item of menu.items) {
    for (const entry of item.kind === 'folder' ? item.items : [item]) {
      if (isPlaceableEntry(entry) && keyOf(entry) === key) return entry
    }
  }

  return undefined
}

/**
 * The label the menu gives the model, media library, or forms `key`, when
 * its entry has one; the sidebar, the breadcrumbs, and the model's record
 * list then use it.
 */
export function entryLabel(menu: { items: readonly MenuItem[] }, key: string): string | undefined {
  return placedEntry(menu, key)?.label || undefined
}

/** The icon the menu gives the model, media library, or forms `key`, when its entry has one. */
export function entryIcon(menu: { items: readonly MenuItem[] }, key: string): string | undefined {
  return placedEntry(menu, key)?.icon || undefined
}

/** The folder or link `key`, or the menu's entry for the model, media library, or forms `key`. */
export function findItem(navigation: Navigation, key: string): MenuItem | undefined {
  for (const item of navigation.items) {
    if (keyOf(item) === key) return item

    if (item.kind === 'folder') {
      const found = item.items.find((entry) => keyOf(entry) === key)

      if (found) return found
    }
  }

  return undefined
}

/**
 * The menu as the server stores it: roles, icons, and the labels and icons
 * of models, the media library, and the forms only when set, and `hidden`
 * only when it lists something. Two menus that save the same compare equal
 * in this form.
 */
export function canonical(navigation: Navigation): Navigation {
  const tidy = <T extends MenuFolder | MenuLink>(item: T): T => {
    const { icon, roles, ...rest } = item
    const copy = { ...rest } as T

    if (icon) copy.icon = icon
    if (roles && roles.length > 0) copy.roles = [...roles]

    return copy
  }

  const entry = (item: MenuEntry): MenuEntry => {
    const own = {
      ...(item.label ? { label: item.label } : {}),
      ...(item.icon ? { icon: item.icon } : {}),
    }

    if (item.kind === 'model') return { kind: 'model', model: item.model, ...own }
    if (item.kind === 'media') return { kind: 'media', ...own }
    if (item.kind === 'forms') return { kind: 'forms', ...own }

    return tidy(item)
  }

  return {
    items: navigation.items.map((item) =>
      item.kind === 'folder' ? { ...tidy(item), items: item.items.map(entry) } : entry(item),
    ),
    ...((navigation.hidden ?? []).length > 0 ? { hidden: [...(navigation.hidden ?? [])] } : {}),
  }
}

/** Whether two menus would save the same. */
export function sameMenu(a: Navigation, b: Navigation): boolean {
  return JSON.stringify(canonical(a)) === JSON.stringify(canonical(b))
}

/**
 * The menu as `viewer` would see it, as `navigation.get` answers for the
 * signed-in person, for the editor's preview of a menu not saved yet:
 * folders and links for their role, models they read, the media library
 * when they may open it, the forms when they manage them, and folders with
 * something left in them. What sits in a folder for other roles is not
 * theirs to see.
 */
export function visibleMenu(navigation: Navigation, viewer: MenuViewer): VisibleMenu {
  const content = viewer.permissions.includes('content.manage')
  const forms = viewer.permissions.includes('forms.manage')
  const shows = (item: MenuFolder | MenuLink): boolean =>
    !item.roles || item.roles.length === 0 || item.roles.includes(viewer.id)
  const entry = (item: MenuEntry): MenuEntry | null => {
    if (item.kind === 'model')
      return content && allows(viewer.scope, item.model, 'read') ? item : null
    if (item.kind === 'media') return content ? item : null
    if (item.kind === 'forms') return forms ? item : null

    return shows(item) ? withoutRoles(item) : null
  }
  const items = navigation.items.flatMap((item): MenuItem[] => {
    if (item.kind !== 'folder') {
      const visible = entry(item)

      return visible ? [visible] : []
    }

    if (!shows(item)) return []

    const children = item.items.flatMap((child) => entry(child) ?? [])

    return children.length > 0 ? [{ ...withoutRoles(item), items: children }] : []
  })

  return { items }
}

function withoutRoles<T extends MenuFolder | MenuLink>(item: T): T {
  const copy = { ...item }
  delete copy.roles

  return copy
}

/**
 * The entry a server error names by its place in the saved menu, such as
 * `items.2.items.0.url` (the first entry of the third item, its URL) or
 * `hidden.1`: its key, so the editor can show the error on its row.
 */
export function keyAtError(navigation: Navigation, error: string): string | undefined {
  const hidden = /^hidden\.(\d+)$/.exec(error)

  if (hidden) return navigation.hidden?.[Number(hidden[1])]

  const match = /^items\.(\d+)(?:\.items\.(\d+))?(?:\.|$)/.exec(error)
  const item = match ? navigation.items[Number(match[1])] : undefined

  if (!match || !item) return undefined
  if (match[2] === undefined) return keyOf(item)

  const entry = item.kind === 'folder' ? item.items[Number(match[2])] : undefined

  return entry ? keyOf(entry) : undefined
}
