import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { i18n } from '../../shared/i18n'
import type { NavBadge } from '../navBadges'
import { registries } from '../registries'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import ContentMenuEntry from './ContentMenuEntry.vue'
import type { MenuEntry } from './menu'

// A package that offers forms registers their kind with a screen and a pill, as Pro does.
const pill = ref<NavBadge | null>(null)
registries.modelKinds.add({
  kind: 'form',
  icon: MODEL_KIND_ICONS.form,
  label: 'panel.kinds.form',
  hint: 'panel.kindHints.form',
  screen: 'acme-forms',
  screenBadge: () => pill.value,
})

const forms: MenuEntry = { kind: 'forms' }

let app: App | undefined
let element: HTMLElement

async function mount(entry: MenuEntry, preview = false): Promise<void> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { render: () => null } },
      { path: '/forms', name: 'acme-forms', component: { render: () => null } },
    ],
  })

  element = document.createElement('div')
  app = createApp({ render: () => h(ContentMenuEntry, { entry, models: [], preview }) })
  app.use(i18n).use(router)
  app.mount(element)
  await router.isReady()
  await nextTick()
}

describe('the forms entry of the editorial menu', () => {
  afterEach(() => {
    app?.unmount()
    app = undefined
    pill.value = null
  })

  it('shows the pill the form kind gives it, and follows it', async () => {
    await mount(forms)

    expect(element.querySelector('.nav-pill')).toBeNull()

    pill.value = { text: '3', tone: 'accent', label: { key: 'unread', values: { n: 3 } } }
    await nextTick()

    expect(element.querySelector('.nav-pill [aria-hidden="true"]')?.textContent).toBe('3')
    expect(element.querySelector('.nav-pill .visually-hidden')?.textContent).toBe('3 unread')
  })

  it('shows no pill in the menu editor’s preview', async () => {
    pill.value = { text: '3', tone: 'accent', label: { key: 'unread', values: { n: 3 } } }
    await mount(forms, true)

    expect(element.querySelector('.nav-pill')).toBeNull()
  })
})
