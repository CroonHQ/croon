import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { i18n } from '../../shared/i18n'
import { registries } from '../registries'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import ModelDialog from './ModelDialog.vue'

// A package that offers forms registers their kind, as Pro does.
registries.modelKinds.add({
  kind: 'form',
  icon: MODEL_KIND_ICONS.form,
  label: 'panel.kinds.form',
  hint: 'panel.kindHints.form',
})

let app: App | undefined

/** Mounts the dialog already open, as a page does that opens it from its address. */
async function mountOpen(kind?: 'form' | 'singleton', area?: 'forms'): Promise<void> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { render: () => null } }],
  })

  app = createApp({ render: () => h(ModelDialog, { open: true, kind, area }) })
  app.use(i18n).use(router)
  app.mount(document.createElement('div'))
  await nextTick()
}

function chosenKind(): string | undefined {
  return document.querySelector<HTMLInputElement>('input[name="model-kind"]:checked')?.value
}

describe('the new-model dialog', () => {
  afterEach(() => {
    app?.unmount()
    app = undefined
  })

  it('starts as the kind it is given when it mounts already open', async () => {
    await mountOpen('singleton')

    expect(chosenKind()).toBe('singleton')
  })

  it('offers only the models’ kinds, as forms are created from their own page', async () => {
    await mountOpen()

    expect(
      [...document.querySelectorAll<HTMLInputElement>('input[name="model-kind"]')].map(
        (input) => input.value,
      ),
    ).toEqual(['collection', 'singleton'])
  })

  it('creates a form, without a choice of kind, from the forms page', async () => {
    await mountOpen(undefined, 'forms')

    expect(document.querySelector('input[name="model-kind"]')).toBeNull()
    expect(document.body.textContent).toContain('New form')
  })

  it('starts as a collection without one', async () => {
    await mountOpen()

    expect(chosenKind()).toBe('collection')
  })
})
