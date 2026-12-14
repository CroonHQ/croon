import type { Component } from 'vue'
import { registries, screenTabs, type Screen } from './registries'
import { isShownKind } from './schema/modelKinds'

/**
 * The sidebar's areas, one shown at a time: Content (the editorial menu),
 * Schema (the structure, and the tools that work on it), and Settings (the
 * project and its people, what it connects to, and keeping the
 * installation).
 */
export const NAV_AREAS = ['content', 'schema', 'settings'] as const

export type NavArea = (typeof NAV_AREAS)[number]

/** The areas that hold groups of screens; Content holds the editorial menu. */
export type NavGroupArea = Exclude<NavArea, 'content'>

/**
 * A group of the sidebar past Content, which the editorial menu arranges:
 * its name, which screens name to be listed in it (`Screen.nav.group`),
 * the i18n key of its label, the area it shows in (Settings when it names
 * none), and the group it goes before, for a package's; without `before`,
 * it goes last.
 */
export interface NavGroupEntry {
  name: string
  label: string
  area?: NavGroupArea
  before?: string
}

/** The core's groups, in order; the core registers them (`core.ts`). */
export const CORE_NAV_GROUPS: NavGroupEntry[] = [
  { name: 'development', label: 'panel.nav.development', area: 'schema' },
  { name: 'settings', label: 'panel.nav.project', area: 'settings' },
  { name: 'connections', label: 'panel.nav.connections', area: 'settings' },
  { name: 'system', label: 'panel.nav.system', area: 'settings' },
]

/** A tab of a screen that gathers several (`?tab=`), with the permission that shows it. */
export interface NavTab<T extends string = string> {
  value: T
  permission: string
}

export interface NavItem {
  /** The name of the route the item opens. */
  route: string
  /** The i18n key of its label. */
  label: string
  icon: Component
  /**
   * The permission that shows it, as the route asks (`meta.permission`); a
   * screen with tabs asks for any of its tabs' permissions.
   */
  permission: string | readonly string[]
  /** Routes below the item's screen, such as one model of the models list. */
  below?: string[]
  /** The screen's tabs, each shown to those with its permission. */
  tabs?: readonly NavTab[]
}

export interface NavGroup {
  name: string
  /** The i18n key of its label. */
  label: string
  area: NavGroupArea
  items: NavItem[]
}

/** The permissions of a screen's tabs, each once: the screen shows to anyone with one of them. */
export function tabsPermission(tabs: readonly NavTab[]): string | readonly string[] {
  const permissions = [...new Set(tabs.map((tab) => tab.permission))]

  return permissions.length === 1 ? (permissions[0] as string) : permissions
}

/**
 * The registered groups in the sidebar's order: each in the order it
 * registered, or before the group it names when that one is registered.
 */
function orderedNavGroups(): NavGroupEntry[] {
  const ordered: NavGroupEntry[] = []

  for (const group of registries.navGroups.all()) {
    const at = ordered.findIndex((placed) => placed.name === group.before)

    ordered.splice(at === -1 ? ordered.length : at, 0, group)
  }

  return ordered
}

/**
 * The sidebar's screens by group, past Content: Development for the
 * structure (the Schema area); Settings for the project and its people,
 * Connections for the services it connects to (email, integrations), and
 * System for keeping the installation (all three in the Settings area);
 * and the groups packages add. They come from the
 * registered screens, in the order they registered or after the item a
 * screen names (`nav.after`), and feed both the sidebar and the
 * breadcrumbs, so both always agree.
 */
export function navGroups(): NavGroup[] {
  return orderedNavGroups().map(({ name, label, area }) => ({
    name,
    label,
    area: area ?? 'settings',
    items: orderedItems(name),
  }))
}

/**
 * The items of group `name`, from the screens that name it. A screen whose
 * `nav.after` names another item of the group follows it, together with
 * every item chained after that one, whatever order they registered in:
 * the items placed after the same one keep the order they registered in,
 * each followed by those placed after it (B after A, C after B, and D
 * after A give A, B, C, D). Every other item comes in the order it
 * registered, and those whose `nav.after` names no item of the group
 * (or that only name one another) come last.
 */
function orderedItems(name: string): NavItem[] {
  const entries = registries.screens.all().flatMap((screen) => {
    const item = groupItem(screen, name)

    return item ? [{ item, after: screen.nav?.after }] : []
  })
  const routes = new Set(entries.map(({ item }) => item.route))
  const anchored = (after: string | undefined, route: string) =>
    after !== undefined && after !== route && routes.has(after)
  const ordered: NavItem[] = []
  const added = new Set<string>()

  const add = (item: NavItem): void => {
    if (added.has(item.route)) return

    added.add(item.route)
    ordered.push(item)

    for (const entry of entries) {
      if (entry.after === item.route && anchored(entry.after, entry.item.route)) add(entry.item)
    }
  }

  for (const entry of entries) {
    if (entry.after === undefined) add(entry.item)
  }

  // Those after an item the group lacks, then any that only name one another.
  for (const entry of entries) {
    if (!anchored(entry.after, entry.item.route)) add(entry.item)
  }

  for (const entry of entries) add(entry.item)

  return ordered
}

/** The item `screen` adds to group `name`, or none when it names another. */
function groupItem(screen: Screen, name: string): NavItem | undefined {
  const route = screen.route.name

  if (screen.nav?.group !== name || typeof route !== 'string') return undefined
  if (screen.route.meta?.modelKind && !isShownKind(screen.route.meta.modelKind)) return undefined

  const tabs = screenTabs(route).map(({ value, permission }) => ({ value, permission }))
  const below = [...(screen.nav.below ?? []), ...screensBelow(route)]

  return {
    route,
    label: screen.nav.label,
    icon: screen.nav.icon,
    permission: tabs.length > 0 ? tabsPermission(tabs) : (screen.route.meta?.permission ?? []),
    ...(below.length > 0 ? { below } : {}),
    ...(tabs.length > 0 ? { tabs } : {}),
  }
}

/** The routes of the screens that say they sit below `route` (`Screen.below`). */
function screensBelow(route: string): string[] {
  return registries.screens
    .all()
    .filter((screen) => screen.below === route && typeof screen.route.name === 'string')
    .map((screen) => String(screen.route.name))
}

/** Whether `can` allows `permission`: one permission, or any of a list. */
export function allowsAny(
  permission: string | readonly string[],
  can: (permission: string) => boolean,
): boolean {
  return typeof permission === 'string' ? can(permission) : permission.some(can)
}

/** The tabs of `tabs` that `can` allows, in order: a screen opens on the first. */
export function visibleTabs<T extends string>(
  tabs: readonly NavTab<T>[],
  can: (permission: string) => boolean,
): T[] {
  return tabs.filter((tab) => can(tab.permission)).map((tab) => tab.value)
}

/**
 * The groups with the items `can` allows and `shows` keeps (by route, for an
 * item that has nothing to show yet); a group left without items is left out.
 */
export function visibleGroups(
  can: (permission: string) => boolean,
  shows: (route: string) => boolean = () => true,
): NavGroup[] {
  return navGroups()
    .map((group) => ({
      ...group,
      items: group.items.filter((item) => allowsAny(item.permission, can) && shows(item.route)),
    }))
    .filter((group) => group.items.length > 0)
}

/** The group and item whose own screen is `route`, for the breadcrumbs. */
export function navEntry(route: string): { group: NavGroup; item: NavItem } | undefined {
  for (const group of navGroups()) {
    const item = group.items.find((candidate) => candidate.route === route)

    if (item) return { group, item }
  }

  return undefined
}

/** The group and item a screen below an item belongs to (`below`), for the breadcrumbs. */
export function navParent(route: string): { group: NavGroup; item: NavItem } | undefined {
  for (const group of navGroups()) {
    const item = group.items.find((candidate) => candidate.below?.includes(route))

    if (item) return { group, item }
  }

  return undefined
}

/** Whether `route` is the item's screen or a screen below it, so the item is current. */
export function isCurrent(item: NavItem, route: string): boolean {
  return item.route === route || (item.below?.includes(route) ?? false)
}
