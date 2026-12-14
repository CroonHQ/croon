import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import { useSession } from '../auth/session'
import type { Asset } from '../media/types'
import type { Schema } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import AssetDrawer from './AssetDrawer.vue'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation,
}))

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
  operation.mockReset()
  useSchema().reset()
  useSession().forget()
  document.body.innerHTML = ''
})

function asset(alt: string, title: string): Asset {
  return {
    id: 'a-1',
    kind: 'file',
    mime: 'application/pdf',
    size: 2048,
    name: 'Guide.pdf',
    file: 'guide.pdf',
    url: '/media/guide.pdf',
    thumbnail: null,
    width: null,
    height: null,
    focalPoint: null,
    alt: { en: alt },
    title: { en: title },
    formats: [],
    maxDerivedWidth: null,
    folder: null,
    sample: false,
    createdAt: '2026-12-01T00:00:00Z',
    updatedAt: '2026-12-01T00:00:00Z',
  }
}

async function type(field: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> {
  field.value = text
  field.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('the asset drawer', () => {
  it('keeps what was typed while saving, and takes the saved values of the rest', async () => {
    let answer: (value: { asset: Asset }) => void = () => undefined
    const schema = {
      hash: 'h',
      locales: [{ code: 'en', name: 'English' }],
      models: [],
      converting: [],
    }

    operation.mockImplementation((name: string) => {
      if (name === 'schema.get') return Promise.resolve(schema as unknown as Schema)
      if (name === 'schema.status') return Promise.resolve({ valid: false })
      if (name === 'assets.get') return Promise.resolve({ asset: asset('', '') })
      if (name === 'assets.usage') {
        return Promise.resolve({ links: [], total: 0, settings: [] })
      }
      if (name === 'assets.update') return new Promise((resolve) => (answer = resolve))

      return Promise.reject(new Error(name))
    })
    await useSchema().load()
    useSession().start({
      type: 'user',
      id: 'u-1',
      name: 'Ada',
      email: 'ada@example.com',
      role: 'admin',
      readOnly: false,
      permissions: ['media.manage'],
      scope: { models: null, locales: null, forms: null },
    })

    const root = document.body.appendChild(document.createElement('div'))
    app = createApp({ render: () => h(AssetDrawer, { assetId: 'a-1', open: true }) })
    app.use(i18n).mount(root)

    const altField = await vi.waitFor(() => {
      const found = document.querySelector<HTMLTextAreaElement>('#asset-alt-en')

      if (!found) throw new Error('No alt field yet')

      return found
    })
    const titleField = document.querySelector<HTMLInputElement>('#asset-title-en')

    if (!titleField) throw new Error('No title field')

    await type(altField, 'A guide')
    await type(titleField, 'Guide')
    document.querySelector('form')?.dispatchEvent(new Event('submit'))
    await nextTick()
    await type(altField, 'A guide to Croon')

    answer({ asset: asset('A guide', 'Guide (saved)') })
    await vi.waitFor(() => expect(titleField.value).toBe('Guide (saved)'))

    expect(altField.value).toBe('A guide to Croon')
    expect(
      [...document.querySelectorAll('button')].find(
        (button) => button.textContent?.trim() === 'Save',
      )?.disabled,
    ).toBe(false)
  })
})
