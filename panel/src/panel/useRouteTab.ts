import { computed, type WritableComputedRef } from 'vue'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'

/** The tab `query` names (`?tab=`) when it is one of `tabs`; otherwise the first. */
export function tabFromQuery<T extends string>(query: LocationQuery, tabs: readonly T[]): T {
  const wanted = query.tab

  return tabs.find((tab) => tab === wanted) ?? (tabs[0] as T)
}

/** The query that shows `tab`: the first tab needs no `tab`, so a plain address opens it. */
export function queryForTab<T extends string>(
  query: LocationQuery,
  tabs: readonly T[],
  tab: T,
): LocationQuery {
  const rest = { ...query }

  delete rest.tab

  return tab === tabs[0] ? rest : { ...rest, tab }
}

/**
 * The tab a settings page shows, kept in its address (`?tab=site`) so a
 * reload or a shared link opens the same one. Switching replaces the
 * history entry rather than adding one; a page's leave guard lets it
 * through, since only the query changes (`useLeaveGuard`).
 */
export function useRouteTab<T extends string>(tabs: () => readonly T[]): WritableComputedRef<T> {
  const route = useRoute()
  const router = useRouter()

  return computed({
    get: () => tabFromQuery(route.query, tabs()),
    set: (tab) => {
      void router.replace({ query: queryForTab(route.query, tabs(), tab) })
    },
  })
}
