import {
  createRouter,
  createWebHistory,
  type RouteLocationNormalized,
  type RouteRecordRaw,
  type Router,
} from 'vue-router'
import { config } from '../shared/config'
import { useSession } from './auth/session'
import { followList } from './content/listReturn'
import { allowsAny, tabsPermission } from './navigation'
import { registries, screenTabs } from './registries'
import { usePreferences } from './preferences/usePreferences'
import { isShownKind } from './schema/modelKinds'
import { useSchema } from './schema/useSchema'

/**
 * The panel's router over the registered screens, with the guard that
 * sends people who are not signed in to the sign-in screen, keeps each
 * screen to those whose permissions open it, and sends a tab that became a
 * screen of its own there (`movedTabScreen`). It also follows the record
 * lists, so a record leads back to its list as it was left (`followList`).
 */
export function createPanelRouter(): Router {
  const router = createRouter({
    history: createWebHistory(config.adminBase),
    routes: registries.screens.all().map((screen) => withTabsPermission(screen.route)),
  })

  router.beforeEach(async (to) => {
    const session = useSession()
    const actor = session.actor.value ?? (await session.load())

    if (!actor && !to.meta.public) {
      return { name: 'login', query: to.fullPath === '/' ? {} : { redirect: to.fullPath } }
    }

    if (actor && to.name === 'login') {
      return { name: 'dashboard' }
    }

    if (to.meta.link) return true

    const moved = movedTabScreen(to)

    if (moved) return { name: moved }

    if (
      (to.meta.permission && !allowsAny(to.meta.permission, session.can)) ||
      (to.meta.modelKind && !isShownKind(to.meta.modelKind))
    ) {
      return { name: 'dashboard' }
    }

    const schema = useSchema()
    const preferences = usePreferences()

    // Without its preferences the panel still works, with the defaults.
    await Promise.all([
      actor && schema.schema.value === null ? schema.load().catch(() => undefined) : undefined,
      actor && !preferences.loaded() ? preferences.load().catch(() => undefined) : undefined,
    ])

    // Content of a model the person may not read is as good as missing.
    const model = typeof to.params.model === 'string' ? schema.modelByApiKey(to.params.model) : null

    if (
      model &&
      (!session.canContent(model.id, 'read') ||
        (to.name === 'record-new' && !session.canContent(model.id, 'create')))
    ) {
      return { name: 'dashboard' }
    }

    return true
  })

  router.afterEach((to, _from, failure) => {
    if (!failure) followList(to)
  })

  return router
}

/**
 * The screen a tab of `to` became (`meta.movedTabs`), when `to` asks for
 * that tab: checked on every navigation, so it applies both when the route
 * is entered and when only its query changes.
 */
export function movedTabScreen(to: Pick<RouteLocationNormalized, 'meta' | 'query'>): string | null {
  const tab = to.query.tab

  return typeof tab === 'string' ? (to.meta.movedTabs?.[tab] ?? null) : null
}

/**
 * A screen with tabs needs any of its tabs' permissions, the core's and
 * those packages add alike, as the sidebar shows it.
 */
function withTabsPermission(route: RouteRecordRaw): RouteRecordRaw {
  const tabs = typeof route.name === 'string' ? screenTabs(route.name) : []

  return tabs.length === 0
    ? route
    : { ...route, meta: { ...route.meta, permission: tabsPermission(tabs) } }
}
