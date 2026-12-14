import type { ColumnSort } from '../content/columnSort'

/**
 * Orders of the media library, as `assets.list` takes them: a field,
 * descending with a leading `-`.
 */
export const ASSET_SORTS = [
  '-createdAt',
  'createdAt',
  'name',
  '-name',
  'type',
  '-type',
  'size',
  '-size',
  'alt',
  '-alt',
] as const

export type AssetSort = (typeof ASSET_SORTS)[number]

/** Newest first, the order of a library nobody has sorted. */
export const DEFAULT_ASSET_SORT: AssetSort = '-createdAt'

/** The orders the grid's menu always offers; it adds the current one when it is another. */
export const GRID_SORTS: readonly AssetSort[] = ['-createdAt', 'createdAt', 'name', '-size']

/** The name of each order in `panel.media.sorts`. */
export const SORT_LABELS: Record<AssetSort, string> = {
  '-createdAt': 'newest',
  createdAt: 'oldest',
  name: 'name',
  '-name': 'nameDescending',
  type: 'type',
  '-type': 'typeDescending',
  size: 'smallest',
  '-size': 'largest',
  alt: 'missingAlt',
  '-alt': 'withAlt',
}

function isAssetSort(value: string): value is AssetSort {
  return (ASSET_SORTS as readonly string[]).includes(value)
}

/** The list's column sort for an order: the default too shows on its column, Uploaded. */
export function columnSortOf(sort: AssetSort): ColumnSort {
  return { key: sort.replace(/^-/, ''), descending: sort.startsWith('-') }
}

/** The order a column sort asks for; the default for none, or for a column that does not sort. */
export function assetSortOf(column: ColumnSort | null): AssetSort {
  if (column === null) return DEFAULT_ASSET_SORT

  const sort = `${column.descending ? '-' : ''}${column.key}`

  return isAssetSort(sort) ? sort : DEFAULT_ASSET_SORT
}

/**
 * The order after a header click, which asks for `column`. A column's
 * third click asks for no sort, which is the default; on Uploaded, whose
 * descending order is the default, it turns to oldest first instead, so
 * every click changes the order.
 */
export function nextAssetSort(current: AssetSort, column: ColumnSort | null): AssetSort {
  if (column === null && current === DEFAULT_ASSET_SORT) return 'createdAt'

  return assetSortOf(column)
}
