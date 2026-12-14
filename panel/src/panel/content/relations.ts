import type { InjectionKey } from 'vue'
import type { Field } from '../schema/types'

/**
 * Whether relation fields may open the record drawer, to create a record to
 * link or edit a linked one. The drawer turns it off, so drawers never stack.
 */
export const recordDrawerKey: InjectionKey<boolean> = Symbol('recordDrawer')

/** The IDs a relation value holds: one for `relation`, an ordered list for `relations`. */
export function relationIds(value: unknown): string[] {
  if (Array.isArray(value)) return value.filter((id): id is string => typeof id === 'string')

  return typeof value === 'string' ? [value] : []
}

/** The model IDs a relation field may link to, in the order its settings list them. */
export function relationModels(field: Pick<Field, 'settings'>): string[] {
  const models = field.settings.models

  return Array.isArray(models) ? models.filter((id): id is string => typeof id === 'string') : []
}

/**
 * The value once `ids` are linked: added after the linked ones (each once)
 * for a list, or the last of them replacing the one of a single relation.
 */
export function withLinked(value: unknown, ids: readonly string[], multiple: boolean): unknown {
  if (!multiple) return ids.at(-1) ?? (typeof value === 'string' ? value : null)

  const current = relationIds(value)

  return [
    ...current,
    ...ids.filter((id, index) => !current.includes(id) && ids.indexOf(id) === index),
  ]
}

/** The value without `id`: a list keeps the others in order, a single relation becomes empty. */
export function withoutLinked(value: unknown, id: string, multiple: boolean): unknown {
  if (!multiple) return null

  const remaining = relationIds(value).filter((item) => item !== id)

  return remaining.length > 0 ? remaining : null
}
