import type { Field, LayoutItem, Model, Section } from './types'

/**
 * Changes to a model's layout, as plain data for `models.update`: fields and
 * groups at the top level come first, then the tabs; groups sit at the top
 * level or in a tab, never in another group. Containers are named by their
 * section ID, or `null` for the top level. Fields, groups, and tabs all move
 * (`moveItem`), within those rules.
 */

export function isSection(item: LayoutItem): item is Section {
  return typeof item !== 'string'
}

function isTab(item: LayoutItem): boolean {
  return isSection(item) && item.kind === 'tab'
}

/** The layout of a model: its tabs and groups, or else its fields in order. */
export function layoutOf(model: Model): LayoutItem[] {
  return model.layout ?? model.fields.map((field) => field.id)
}

export function hasSections(items: readonly LayoutItem[]): boolean {
  return items.some(isSection)
}

/** Every tab and group, depth first. */
export function sectionsOf(items: readonly LayoutItem[]): Section[] {
  return items.filter(isSection).flatMap((section) => [section, ...sectionsOf(section.items)])
}

/** The field IDs inside an item, depth first. */
export function fieldIdsOf(item: LayoutItem): string[] {
  return isSection(item) ? item.items.flatMap(fieldIdsOf) : [item]
}

/** The items of a container: a section, or the top level without its tabs. */
export function itemsOf(items: readonly LayoutItem[], container: string | null): LayoutItem[] {
  if (container === null) return items.filter((item) => !isTab(item))

  return sectionsOf(items).find((section) => section.id === container)?.items ?? []
}

/** The ID of an item: a field ID, or a section's ID once it has one. */
export function idOf(item: LayoutItem): string | undefined {
  return isSection(item) ? item.id : item
}

/** A field or a section anywhere in the layout, by its ID. */
export function findItem(items: readonly LayoutItem[], id: string): LayoutItem | undefined {
  for (const item of items) {
    if (idOf(item) === id) return item

    const inside = isSection(item) ? findItem(item.items, id) : undefined

    if (inside !== undefined) return inside
  }

  return undefined
}

/**
 * The container holding a field or a group (`null` for the top level, as
 * for tabs), or undefined when the layout lacks it.
 */
export function containerOf(items: readonly LayoutItem[], id: string): string | null | undefined {
  if (items.some((item) => idOf(item) === id)) return null

  return sectionsOf(items).find((section) => section.items.some((item) => idOf(item) === id))?.id
}

/** Applies `change` to the items of `container`, wherever it is. */
function mapContainer(
  items: readonly LayoutItem[],
  container: string | null,
  change: (items: LayoutItem[]) => LayoutItem[],
): LayoutItem[] {
  if (container === null) return change([...items])

  return items.map((item) =>
    isSection(item)
      ? {
          ...item,
          items:
            item.id === container
              ? change([...item.items])
              : mapContainer(item.items, container, change),
        }
      : item,
  )
}

/** The layout without a field or a section (and what the section holds). */
export function withoutItem(items: readonly LayoutItem[], id: string): LayoutItem[] {
  return items
    .filter((item) => idOf(item) !== id)
    .map((item) => (isSection(item) ? { ...item, items: withoutItem(item.items, id) } : item))
}

/**
 * The items an item moves among with "up" and "down": the tabs for a tab,
 * otherwise the fields and groups of its container.
 */
export function siblingsOf(items: readonly LayoutItem[], id: string): LayoutItem[] {
  const item = findItem(items, id)

  if (item !== undefined && isTab(item)) return items.filter(isTab)

  const container = containerOf(items, id)

  return container === undefined ? [] : itemsOf(items, container)
}

/**
 * Where an item may go: a field anywhere, a group to the top level or a
 * tab (never into another group), a tab nowhere (it only changes order).
 */
export function containersFor(items: readonly LayoutItem[], id: string): (string | null)[] {
  const item = findItem(items, id)

  if (item === undefined || isTab(item)) return []

  const sections = sectionsOf(items).filter(
    (section) => section.id !== undefined && section.id !== id,
  )
  const allowed = isSection(item) ? sections.filter((section) => section.kind === 'tab') : sections

  return [null, ...allowed.flatMap((section) => (section.id ? [section.id] : []))]
}

/**
 * Moves a field or a group to `index` inside `container`, or a tab to
 * `index` among the tabs (its container is ignored); past the end it goes
 * last. At the top level, fields and groups stay above the tabs. A move
 * the layout forbids (a group into a group) leaves the layout as it is.
 */
export function moveItem(
  items: readonly LayoutItem[],
  id: string,
  container: string | null,
  index: number,
): LayoutItem[] {
  const item = findItem(items, id)

  if (item === undefined) return [...items]

  if (isTab(item)) {
    const rest = items.filter((candidate) => candidate !== item)
    const tabs = rest.filter(isTab)
    tabs.splice(Math.max(0, Math.min(index, tabs.length)), 0, item)

    return [...itemsOf(rest, null), ...tabs]
  }

  if (!containersFor(items, id).includes(container)) return [...items]

  return mapContainer(withoutItem(items, id), container, (children) => {
    const limit = container === null ? itemsOf(children, null).length : children.length
    children.splice(Math.max(0, Math.min(index, limit)), 0, item)

    return children
  })
}

/**
 * Adds a tab at the end, or a group at the end of `container` (above the
 * tabs at the top level).
 */
export function addSection(
  items: readonly LayoutItem[],
  section: Section,
  container: string | null = null,
): LayoutItem[] {
  if (section.kind === 'tab') return [...items, section]

  return mapContainer(items, container, (children) => {
    children.splice(
      container === null ? itemsOf(children, null).length : children.length,
      0,
      section,
    )

    return children
  })
}

/**
 * Removes a tab or a group and keeps what it held: a group's fields take its
 * place; a tab's fields and groups go to the end of the top level, above the
 * other tabs.
 */
export function removeSection(items: readonly LayoutItem[], sectionId: string): LayoutItem[] {
  const tab = items.find((item) => isSection(item) && item.id === sectionId)

  if (tab && isSection(tab) && tab.kind === 'tab') {
    const rest = items.filter((item) => item !== tab)
    const top = itemsOf(rest, null)

    return [...top, ...tab.items, ...rest.filter(isTab)]
  }

  return items.flatMap((item) => {
    if (!isSection(item)) return [item]
    if (item.id === sectionId) return item.items

    return [{ ...item, items: removeSection(item.items, sectionId) }]
  })
}

/**
 * Renames a section, or sets whether a group starts collapsed and when it
 * shows (a null `condition` takes it away; left out, it stays).
 */
export function updateSection(
  items: readonly LayoutItem[],
  sectionId: string,
  changes: Pick<Section, 'label'> & Partial<Pick<Section, 'collapsed' | 'condition'>>,
): LayoutItem[] {
  return items.map((item) => {
    if (!isSection(item)) return item
    if (item.id === sectionId) {
      if (item.kind === 'tab') return { ...item, label: changes.label }

      const { condition, ...group } = { ...item, ...changes }

      return condition ? { ...group, condition } : group
    }

    return { ...item, items: updateSection(item.items, sectionId, changes) }
  })
}

/**
 * Where a section sits in a layout, as the server keys its errors, such as
 * `layout.2.items.0`: the very section given, or the one with its ID.
 */
export function sectionPath(
  items: readonly LayoutItem[],
  section: Section,
  prefix = 'layout',
): string | undefined {
  for (const [index, item] of items.entries()) {
    if (!isSection(item)) continue

    const path = `${prefix}.${index}`

    if (item === section || (section.id !== undefined && item.id === section.id)) return path

    const inside = sectionPath(item.items, section, `${path}.items`)

    if (inside !== undefined) return inside
  }

  return undefined
}

/** Whether a key of a value, such as the error key `title` or `title.ca`, belongs to a field. */
export function keyBelongsTo(key: string, field: Field): boolean {
  return key === field.apiKey || key.startsWith(`${field.apiKey}.`)
}

/**
 * IDs of the sections holding a field named by one of `keys`, such as the
 * fields with an error or with unsaved changes (`title`, `title.ca`).
 */
export function sectionsHolding(
  items: readonly LayoutItem[],
  fields: readonly Field[],
  keys: readonly string[],
): Set<string> {
  const holding = new Set(
    fields.filter((field) => keys.some((key) => keyBelongsTo(key, field))).map((field) => field.id),
  )

  return new Set(
    sectionsOf(items)
      .filter((section) => fieldIdsOf(section).some((id) => holding.has(id)))
      .flatMap((section) => (section.id ? [section.id] : [])),
  )
}
