import * as vue from 'vue'
import * as vueI18n from 'vue-i18n'
import * as vueRouter from 'vue-router'
import * as croonPanel from './croonPanel'
import { SHARED_GLOBAL, type PANEL_EXPORTS } from './sharedNames'

type PanelName = (typeof PANEL_EXPORTS)[number]

/**
 * `@croon/panel` as the panel shares it: `croonPanel.ts`, which must export
 * exactly the values `PANEL_EXPORTS` names, as the preset reads them (else
 * this type is `never`, and sharing it does not compile).
 */
type PanelExports = [keyof typeof croonPanel] extends [PanelName]
  ? [PanelName] extends [keyof typeof croonPanel]
    ? typeof croonPanel
    : never
  : never

/**
 * What the panel shares with the modules it loads: its own Vue, router,
 * and translations, `@croon/panel`, and a loader of the rich text
 * editor's packages. A module built with the preset reads them from here
 * instead of bundling copies, so it runs on the panel's very instances.
 */
export interface PanelShared {
  vue: typeof vue
  vueRouter: typeof vueRouter
  vueI18n: typeof vueI18n
  panel: PanelExports
  richText: () => Promise<Record<string, object>>
}

/** Puts what the panel shares where modules read it, before any loads. */
export function exposeShared(): void {
  const shared: PanelShared = {
    vue,
    vueRouter,
    vueI18n,
    panel: croonPanel,
    richText: async () => (await import('./richText')).richTextPackages,
  }

  Object.defineProperty(globalThis, SHARED_GLOBAL, {
    value: Object.freeze(shared),
    configurable: false,
  })
}
