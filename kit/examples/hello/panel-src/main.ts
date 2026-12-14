import type { PanelRegistries } from '@croon/panel'
import { Hand } from '@lucide/vue'
import HelloScreen from './HelloScreen.vue'
import { messages } from './messages'

/**
 * The extension's panel code. The panel calls `register()` once, as it
 * starts, with its registries: this adds the Hello screen to Settings ›
 * Project and the screen's strings in each of the panel's languages.
 */
export function register(registries: PanelRegistries): void {
  registries.screens.add({
    route: {
      path: '/hello',
      name: 'hello',
      component: HelloScreen,
      meta: { permission: 'project.manage' },
    },
    nav: { group: 'settings', label: 'hello.nav', icon: Hand },
  })

  for (const [locale, strings] of Object.entries(messages)) {
    registries.translations.add(locale as keyof typeof messages, { hello: strings })
  }
}
