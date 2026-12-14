import { sortableFields } from '../schema/modelOptions'
import type { Field, Model } from '../schema/types'
import { titleField } from './listColumns'

/**
 * A record list sorted by one of its columns, which a person picks for
 * their own view: the page address keeps it (`?sort=-price`), and
 * `records.list` takes it as the Content API names sort keys (a field's API
 * name, or `updatedAt`). It never changes the model's default order.
 */
export interface ColumnSort {
  key: string
  descending: boolean
}

/**
 * Whether people may sort the record list of `model` by its columns: not
 * in a manual order, whose list always shows the order editors drag
 * records into. The one place this is decided.
 */
export function sortsByColumn(model: Pick<Model, 'defaultOrder'>): boolean {
  return model.defaultOrder?.by !== 'manual'
}

/** The sort key of the built-in column of when records last changed. */
export const UPDATED_KEY = 'updatedAt'

/** The key a field's column sorts by: its API name, when its values sort. */
export function sortKeyOf(model: Pick<Model, 'fields'>, field: Field | undefined): string | null {
  return field && sortableFields(model).includes(field) ? field.apiKey : null
}

/** The sort key of the title column: the title field's, when it sorts. */
export function titleSortKey(model: Model): string | null {
  return sortKeyOf(model, titleField(model))
}

/**
 * The sort a page address asks for (`sort=price` or `sort=-price`), when
 * it names a column of `model` that sorts and the model sorts by columns;
 * null otherwise, so an old or edited link falls back to the default order
 * instead of failing.
 */
export function columnSortFrom(
  value: unknown,
  model: Pick<Model, 'fields' | 'defaultOrder'>,
): ColumnSort | null {
  const text = Array.isArray(value) ? value[0] : value

  if (typeof text !== 'string' || !sortsByColumn(model)) return null

  const descending = text.startsWith('-')
  const key = descending ? text.slice(1) : text
  const keys = [UPDATED_KEY, ...sortableFields(model).map((field) => field.apiKey)]

  return keys.includes(key) ? { key, descending } : null
}

/** The sort as the address and `records.list` write it; undefined for none. */
export function formatColumnSort(sort: ColumnSort | null): string | undefined {
  if (!sort) return undefined

  return sort.descending ? `-${sort.key}` : sort.key
}

/**
 * The sort after clicking the column `key`: ascending first, then
 * descending, then back to the model's default order (null).
 */
export function nextColumnSort(current: ColumnSort | null, key: string): ColumnSort | null {
  if (current?.key !== key) return { key, descending: false }

  return current.descending ? null : { key, descending: true }
}

/** The `aria-sort` of the column `key`'s header. */
export function ariaSortOf(
  current: ColumnSort | null,
  key: string,
): 'ascending' | 'descending' | 'none' {
  if (current?.key !== key) return 'none'

  return current.descending ? 'descending' : 'ascending'
}
