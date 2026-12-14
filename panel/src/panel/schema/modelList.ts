import type { LocationQueryValue } from 'vue-router'
import { matchesSearch } from '../../shared/search'
import type { Model } from './types'

/**
 * The models of the Models or Blocks list that a search finds: those whose
 * label or API name holds every word typed, without case or accents, in
 * the list's order. The lists are short, so they search in the browser.
 */
export function findModels<T extends Pick<Model, 'label' | 'apiKey'>>(
  models: readonly T[],
  query: string,
): T[] {
  return models.filter((model) => matchesSearch(query, [model.label, model.apiKey]))
}

/**
 * How the Models or Blocks list is shown: in the stored order (`manual`,
 * the only one that can be dragged), or by label from A to Z or Z to A.
 * Sorting changes the view only, never the stored order.
 */
export const MODEL_LIST_SORTS = ['manual', 'az', 'za'] as const

export type ModelListSort = (typeof MODEL_LIST_SORTS)[number]

/** The sort a page address names (`?sort=az`); anything else is the stored order. */
export function sortFromQuery(
  value: LocationQueryValue | LocationQueryValue[] | undefined,
): ModelListSort {
  return MODEL_LIST_SORTS.find((sort) => sort !== 'manual' && sort === value) ?? 'manual'
}

/**
 * The models in the order `sort` shows them: as given for `manual`, or by
 * label in the panel's language (`locale`), the API name breaking ties so
 * the order never depends on where a model was stored.
 */
export function sortModels<T extends Pick<Model, 'label' | 'apiKey'>>(
  models: readonly T[],
  sort: ModelListSort,
  locale: string,
): T[] {
  if (sort === 'manual') return [...models]

  const collator = new Intl.Collator(locale, { sensitivity: 'base', numeric: true })
  const direction = sort === 'az' ? 1 : -1

  return [...models].sort(
    (a, b) =>
      direction * (collator.compare(a.label, b.label) || collator.compare(a.apiKey, b.apiKey)),
  )
}

/**
 * Whether the Models or Blocks list lets people drag its items into place:
 * `ready` when the schema can be edited and the list shows every item in
 * the stored order; `sorted` when the list is sorted by label and
 * `searching` when only a search stands in the way, so the list can say
 * why; `off` otherwise.
 */
export function modelListReorderMode(conditions: {
  editable: boolean
  searching: boolean
  sorted?: boolean
}): 'ready' | 'sorted' | 'searching' | 'off' {
  if (!conditions.editable) return 'off'
  if (conditions.sorted === true) return 'sorted'

  return conditions.searching ? 'searching' : 'ready'
}
