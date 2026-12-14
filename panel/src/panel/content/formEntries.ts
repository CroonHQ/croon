import { isSection } from '../schema/layout'
import type { Field, LayoutItem, Section } from '../schema/types'

/** A field of the record editor, or a group with the fields it shows. */
export type FormEntry =
  { key: string; field: Field } | { key: string; group: Section & { id: string }; fields: Field[] }

/**
 * What a part of the record editor shows of `items`: its fields, and its
 * groups with their fields, leaving out the fields and groups `hidden`
 * names (see `hiddenIds`) and any the model no longer has.
 */
export function formEntries(
  items: readonly LayoutItem[],
  fields: readonly Field[],
  hidden: ReadonlySet<string> = new Set(),
): FormEntry[] {
  const byId = new Map(fields.map((field) => [field.id, field]))
  const fieldsOf = (ids: readonly LayoutItem[]): Field[] =>
    ids.flatMap((id) => {
      const field = typeof id === 'string' && !hidden.has(id) ? byId.get(id) : undefined

      return field ? [field] : []
    })

  return items.flatMap((item): FormEntry[] => {
    if (!isSection(item)) return fieldsOf([item]).map((field) => ({ key: field.id, field }))
    if (item.id === undefined || hidden.has(item.id)) return []

    return [{ key: item.id, group: { ...item, id: item.id }, fields: fieldsOf(item.items) }]
  })
}
