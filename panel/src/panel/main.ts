import { createApp } from 'vue'
import { onUnauthorized } from '../shared/api'
import { config } from '../shared/config'
import { i18n } from '../shared/i18n'
import { markClassicScrollbars } from '../shared/scrollbars'
import { useSession } from './auth/session'
import { usePreferences } from './preferences/usePreferences'
import { useProject } from './project/useProject'
import { useSchema } from './schema/useSchema'
import App from './App.vue'
import { registerCore } from './core'
import { loadModules } from './modules/loadModules'
import { moduleFailures } from './modules/moduleFailures'
import { registries } from './registries'
import { createPanelRouter } from './router'
import '@fontsource-variable/inter'
import '../styles/main.scss'

/**
 * Starts the panel: the core registers what it offers, then the modules
 * the server lists (Pro, and through it extensions) load on the panel's
 * shared Vue and add to the same registries, and only then is the router
 * made and the app mounted, so every screen and editor is in place.
 */
async function start(): Promise<void> {
  markClassicScrollbars()
  registerCore(registries)

  // What modules share loads only for an installation that has some; without it, the panel starts without them.
  if (config.modules.length > 0) {
    try {
      ;(await import('./modules/shared')).exposeShared()
      moduleFailures.value = await loadModules(config.modules, registries)
    } catch (error) {
      console.error('Croon could not share the panel with its modules:', error)
    }
  }

  const router = createPanelRouter()
  const session = useSession()

  // A session that ends while the panel is open leads back to the sign-in screen.
  onUnauthorized(() => {
    if (session.actor.value === null) return

    session.forget()
    useSchema().reset()
    usePreferences().reset()
    void router.replace({ name: 'login', query: { redirect: router.currentRoute.value.fullPath } })
  })

  // The sign-in screen shows the project's name, logo, and colour; the browser's copy paints them meanwhile.
  void useProject()
    .loadBrand()
    .catch(() => undefined)

  createApp(App).use(i18n).use(router).mount('#app')
}

void start()
