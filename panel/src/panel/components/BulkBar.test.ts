import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import BulkBar from './BulkBar.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

type Props = InstanceType<typeof BulkBar>['$props']

function mount(props: Props): HTMLElement {
  const root = document.createElement('div')
  app = createApp({
    render: () => h(BulkBar, props, () => h('button', { type: 'button' }, 'Archive')),
  })
  app.use(i18n).mount(root)

  return root
}

function clearButton(root: HTMLElement): HTMLButtonElement | undefined {
  return [...root.querySelectorAll('button')].find(
    (button) => button.getAttribute('aria-label') === 'Clear selection',
  )
}

describe('a bulk bar', () => {
  it('names its group, says how many are ticked, and shows its actions', () => {
    const root = mount({ label: 'Selected posts', count: 3 })

    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('Selected posts')
    expect(root.querySelector('[role="status"]')?.textContent?.trim()).toBe('3 selected')
    expect(root.textContent).toContain('Archive')
  })

  it('clears the selection', () => {
    const onClear = vi.fn()
    const root = mount({ label: 'Selected', count: 1, onClear })

    clearButton(root)?.click()

    expect(onClear).toHaveBeenCalledOnce()
  })

  it('says how far an action has got while it runs, and keeps the selection', () => {
    const root = mount({
      label: 'Selected',
      count: 4,
      busy: true,
      progress: { done: 2, total: 4 },
      note: 'Nothing applies',
    })

    expect(root.querySelector('[role="status"]')?.textContent?.trim()).toBe('Working on 2 of 4…')
    expect(clearButton(root)?.disabled).toBe(true)
    expect(root.textContent).toContain('Nothing applies')
  })
})
