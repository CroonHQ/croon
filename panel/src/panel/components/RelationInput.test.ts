import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import { useSession } from '../auth/session'
import type { EditorRecord } from '../content/types'
import type { Schema } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import RelationInput from './RelationInput.vue'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', () => ({ operation }))

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
  operation.mockReset()
  useSchema().reset()
  useSession().forget()
})

async function mount(
  props: { label: string; models: readonly string[]; multiple?: boolean },
  initial: unknown,
) {
  const value = ref<unknown>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(RelationInput, {
        id: 'author',
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: unknown) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)
  await vi.waitFor(() => expect(root.querySelector('[aria-busy="true"]')).toBeNull())

  return { value, root }
}

describe('a relation input', () => {
  it('names its linked records by its label and removes one, without a schema field', async () => {
    const { value, root } = await mount({ label: 'Author', models: ['m_people'] }, 'r-1')

    expect(root.querySelector('ul')?.getAttribute('aria-label')).toBe('Records linked in Author')

    root.querySelector<HTMLButtonElement>('#author-remove-r-1')?.click()
    await nextTick()

    expect(value.value).toBeNull()
    expect(root.textContent).toContain('No records linked yet.')
  })

  it('keeps several records in a list with multiple', async () => {
    const { value, root } = await mount({ label: 'Related', models: ['m_posts'], multiple: true }, [
      'r-1',
      'r-2',
    ])

    expect(root.querySelectorAll('li')).toHaveLength(2)

    root.querySelector<HTMLButtonElement>('#author-remove-r-2')?.click()
    await nextTick()

    expect(value.value).toEqual(['r-1'])
  })

  it.each([100, 101])('loads every card of a field with %i records', async (count) => {
    const schema = {
      hash: 'h',
      locales: [{ code: 'en' }],
      models: [
        {
          id: 'm_posts',
          apiKey: 'post',
          kind: 'collection',
          label: 'Post',
          fields: [{ id: 'f_title', apiKey: 'title', type: 'text', localized: false }],
        },
      ],
      converting: [],
    } as unknown as Schema
    // Like the server, which refuses more IDs than one page holds.
    operation.mockImplementation((name: string, input?: { ids: string[] }) => {
      if (name === 'schema.get') return Promise.resolve(schema)
      if (name === 'schema.status') return Promise.resolve({ valid: false })
      if (name !== 'records.list' || !input) return Promise.reject(new Error(name))
      if (input.ids.length > 100) return Promise.reject(new Error('Too many IDs'))

      return Promise.resolve({
        records: input.ids.map(
          (id) =>
            ({
              id,
              model: 'post',
              status: 'draft',
              locales: null,
              draft: { title: `Post ${id}` },
            }) as unknown as EditorRecord,
        ),
      })
    })
    await useSchema().load()
    useSession().start({
      type: 'user',
      id: 'u-1',
      name: 'Ada',
      email: 'ada@example.com',
      role: 'admin',
      readOnly: false,
      permissions: ['content.manage'],
      scope: { models: null, locales: null, forms: null },
    })
    const ids = Array.from({ length: count }, (_, index) => `r-${index}`)
    const { root } = await mount({ label: 'Related', models: ['m_posts'], multiple: true }, ids)

    const titles = [...root.querySelectorAll('li')].map((item) => item.textContent)

    expect(titles).toHaveLength(count)
    expect(titles.at(-1)).toContain(`Post r-${count - 1}`)
    expect(root.textContent).not.toContain('Deleted record')
  })
})
