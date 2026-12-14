/**
 * Whether a record list lets people drag its records into place: `ready`
 * when the model has a manual order, the person may edit its records, no
 * field is being converted, and the list shows the whole order (no search
 * and no filters); `searching` or `filtering` when only the search or the
 * filters stand in the way (the search first), so the list can say why;
 * `off` otherwise.
 */
export type ReorderMode = 'ready' | 'searching' | 'filtering' | 'off'

export interface ReorderConditions {
  manual: boolean
  canEdit: boolean
  converting: boolean
  searching: boolean
  filtering: boolean
}

export function reorderMode(conditions: ReorderConditions): ReorderMode {
  if (!conditions.manual || !conditions.canEdit || conditions.converting) return 'off'
  if (conditions.searching) return 'searching'

  return conditions.filtering ? 'filtering' : 'ready'
}

/**
 * Where a record now stands, as `records.move` takes it: the ID of the
 * record right before it in `ids`, null when it comes first, and undefined
 * when it is not listed.
 */
export function placeOf(ids: readonly string[], id: string): string | null | undefined {
  const index = ids.indexOf(id)

  if (index < 0) return undefined

  return index === 0 ? null : (ids[index - 1] ?? null)
}
