import { shallowRef } from 'vue'
import type { LocationQuery, RouteLocationNormalized, RouteLocationRaw } from 'vue-router'

/**
 * How the person last had each model's record list: its page address's
 * query (filters and column sort), by the model's API name. A record's ways
 * back to its list use it, so the list returns as it was left. The router
 * follows every navigation (`followList`): the lists are remembered while
 * the person moves among lists and records, and forgotten on any other
 * screen, signing out included, so they never surprise anyone later.
 */
const queries = shallowRef<ReadonlyMap<string, LocationQuery>>(new Map())

/** The screens of a model's records, which keep its list remembered. */
const RECORD_SCREENS = ['record', 'record-new']

/** Remembers the list `to` shows, or forgets them all once `to` is neither a list nor a record. */
export function followList(to: Pick<RouteLocationNormalized, 'name' | 'params' | 'query'>): void {
  if (to.name === 'records') {
    queries.value = new Map(queries.value).set(String(to.params.model), to.query)
  } else if (!RECORD_SCREENS.includes(String(to.name))) {
    queries.value = new Map()
  }
}

/** Where a record of the model goes back to: its list as the person left it. */
export function listRoute(model: string): RouteLocationRaw {
  return { name: 'records', params: { model }, query: queries.value.get(model) ?? {} }
}

/**
 * Where the sidebar's entry of a model leads from `current`: back to the
 * list as it was left from one of the model's records, and to the whole
 * list from anywhere else, the list itself included.
 */
export function menuListRoute(
  model: string,
  current: Pick<RouteLocationNormalized, 'name' | 'params'>,
): RouteLocationRaw {
  return RECORD_SCREENS.includes(String(current.name)) && current.params.model === model
    ? listRoute(model)
    : { name: 'records', params: { model } }
}
