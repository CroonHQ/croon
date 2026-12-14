import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import CollapsibleSection from './CollapsibleSection.vue'

let app: App | undefined
let root: HTMLElement

function mount(props: Record<string, unknown>, open = ref(false)): typeof open {
  root = document.createElement('div')
  app = createApp({
    render: () =>
      h(
        CollapsibleSection,
        {
          title: 'Address',
          ...props,
          open: open.value,
          'onUpdate:open': (value: boolean) => (open.value = value),
        },
        () => h('p', 'Inside'),
      ),
  })
  app.use(i18n).mount(root)
  return open
}

function details(): HTMLDetailsElement {
  return root.querySelector('details') as HTMLDetailsElement
}

describe('a collapsible section', () => {
  afterEach(() => {
    app?.unmount()
    app = undefined
  })

  it('shows its title and holds its content', () => {
    mount({})

    expect(root.querySelector('summary')?.textContent).toContain('Address')
    expect(root.querySelector('p')?.textContent).toBe('Inside')
    expect(details().open).toBe(false)
  })

  it('opens as its model says and reports when it is toggled', async () => {
    const open = mount({}, ref(true))
    await nextTick()
    expect(details().open).toBe(true)

    details().open = false
    details().dispatchEvent(new Event('toggle'))
    await nextTick()

    expect(open.value).toBe(false)
  })

  it('says it holds an error before it says it holds changes', () => {
    mount({ invalid: true, changed: true })

    expect(root.querySelector('summary')?.textContent).toContain('has errors')
    expect(root.querySelector('summary')?.textContent).not.toContain('unsaved')
  })

  it('says it holds unsaved changes', () => {
    mount({ changed: true })

    expect(root.querySelector('summary')?.textContent).toContain('has unsaved changes')
  })
})
