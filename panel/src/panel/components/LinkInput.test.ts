import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import LinkInput from './LinkInput.vue'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', () => ({ operation }))

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

function mount(props: Record<string, unknown>, initial: unknown = null) {
  const value = ref<unknown>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(LinkInput, {
        id: 'target',
        label: 'Target',
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: unknown) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)

  return { value, root }
}

function kinds(root: HTMLElement): string[] {
  return [...root.querySelectorAll<HTMLInputElement>('input[name="target-kind"]')].map(
    (input) => input.value,
  )
}

describe('a link input', () => {
  it('offers a path or an address without models, and stores what is typed', async () => {
    const { value, root } = mount({})

    expect(kinds(root)).toEqual(['path', 'url'])

    const input = root.querySelector<HTMLInputElement>('#target') as HTMLInputElement
    input.value = '/about'
    input.dispatchEvent(new Event('input'))

    expect(value.value).toEqual({ type: 'path', value: '/about' })

    const url = root.querySelector<HTMLInputElement>('input[value="url"]') as HTMLInputElement
    url.checked = true
    url.dispatchEvent(new Event('change'))
    await nextTick()

    expect(value.value).toBeNull()
    expect(root.querySelector<HTMLInputElement>('#target')?.type).toBe('url')
  })

  it('offers a record when models are given, chosen as a relation is', async () => {
    const { root } = mount({ models: ['m_pages'] }, { type: 'record', value: 'r-1' })
    await vi.waitFor(() => expect(root.querySelector('[aria-busy="true"]')).toBeNull())

    expect(kinds(root)).toEqual(['path', 'url', 'record'])
    expect(root.querySelector('ul')?.getAttribute('aria-label')).toBe('Records linked in Target')
  })
})
