import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import type { Asset } from '../media/types'
import MediaInput from './MediaInput.vue'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', () => ({ operation }))

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
  operation.mockReset()
})

function asset(id: string, name: string): Asset {
  return {
    id,
    name,
    kind: 'image',
    size: 2048,
    width: 1600,
    height: 900,
    alt: {},
    title: {},
  } as Asset
}

async function mount(
  props: { label: string; multiple?: boolean; aspectRatio?: string },
  initial: unknown,
) {
  const value = ref<unknown>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(MediaInput, {
        id: 'cover',
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: unknown) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)
  await vi.waitFor(() => expect(root.querySelector('[aria-busy="true"]')).toBeNull())

  return { value, root }
}

describe('a media input', () => {
  it('holds one asset by default, named by its label, without a schema field', async () => {
    const { value, root } = await mount({ label: 'Cover' }, null)

    expect(root.querySelector('[role="group"]')?.id).toBe('cover')
    expect(root.textContent).toContain('No file yet.')
    expect(operation).not.toHaveBeenCalled()
    expect(value.value).toBeNull()
  })

  it('lists several assets, hints at the proportions, and removes one from the value', async () => {
    operation.mockResolvedValue({ assets: [asset('a-1', 'One.jpg'), asset('a-2', 'Two.jpg')] })
    const { value, root } = await mount({ label: 'Photos', multiple: true, aspectRatio: '16:9' }, [
      'a-1',
      'a-2',
    ])

    expect(operation).toHaveBeenCalledWith('assets.list', { ids: ['a-1', 'a-2'], limit: 100 })
    expect(root.querySelector('ul')?.getAttribute('aria-label')).toBe('Files in Photos')
    expect(root.textContent).toContain('Suggested proportions: 16:9')

    root.querySelector<HTMLButtonElement>('#cover-remove-a-1')?.click()
    await nextTick()

    expect(value.value).toEqual(['a-2'])
    expect(root.querySelector('#cover-choose')).not.toBeNull()
  })

  it.each([100, 101])('loads every card of a field with %i files', async (count) => {
    const ids = Array.from({ length: count }, (_, index) => `a-${index}`)
    // Like the server, which refuses more IDs than one page holds.
    operation.mockImplementation((_name: string, input: { ids: string[] }) =>
      input.ids.length > 100
        ? Promise.reject(new Error('Too many IDs'))
        : Promise.resolve({ assets: input.ids.map((id) => asset(id, `${id}.jpg`)) }),
    )
    const { root } = await mount({ label: 'Photos', multiple: true }, ids)

    const names = [...root.querySelectorAll('li')].map((item) => item.textContent)

    expect(names).toHaveLength(count)
    expect(names.at(-1)).toContain(`a-${count - 1}.jpg`)
    expect(root.textContent).not.toContain('Deleted file')
  })
})
