import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import FilterChips from './FilterChips.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

type Props = InstanceType<typeof FilterChips>['$props']

function mount(props: Props): HTMLElement {
  const root = document.createElement('div')
  app = createApp({ render: () => h(FilterChips, props) })
  app.use(i18n).mount(root)

  return root
}

describe('filter chips', () => {
  it('shows each filter in words, in a group named Filters', () => {
    const root = mount({
      chips: [
        { key: 'status', label: 'Status', condition: 'is', value: 'Published' },
        { key: 'image', label: 'Image', condition: 'is empty' },
      ],
    })

    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('Filters')
    expect(
      [...root.querySelectorAll('li')].map((item) => item.textContent?.replace(/\s+/g, ' ').trim()),
    ).toEqual(['Status is Published', 'Image is empty'])
  })

  it('removes one filter by its key, or clears them all', () => {
    const onRemove = vi.fn()
    const onClear = vi.fn()
    const root = mount({
      chips: [{ key: 'price', label: 'Price', condition: 'is greater than', value: '10' }],
      label: 'Active filters',
      onRemove,
      onClear,
    })

    const remove = root.querySelector<HTMLButtonElement>('li button')
    expect(remove?.getAttribute('aria-label')).toBe('Remove filter: Price is greater than 10')
    remove?.click()
    expect(onRemove).toHaveBeenCalledWith('price')

    const clear = [...root.querySelectorAll('button')].find(
      (button) => button.textContent?.trim() === 'Clear all',
    )
    clear?.click()
    expect(onClear).toHaveBeenCalledOnce()
    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('Active filters')
  })
})
