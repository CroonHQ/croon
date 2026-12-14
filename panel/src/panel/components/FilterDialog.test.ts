import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import FilterDialog from './FilterDialog.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
  document.body.innerHTML = ''
})

type Props = Omit<InstanceType<typeof FilterDialog>['$props'], 'open'>

async function mountOpen(props: Props) {
  const open = ref(true)
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({
    render: () =>
      h(
        FilterDialog,
        {
          open: open.value,
          'onUpdate:open': (value: boolean) => (open.value = value),
          ...props,
        },
        {
          default: () => h('label', ['Value', h('input', { name: 'value' })]),
          outside: () => h('p', { class: 'outside' }, 'Picker'),
        },
      ),
  })
  app.use(i18n).mount(root)
  await nextTick()

  return open
}

function addButton(): HTMLButtonElement | undefined {
  return [...document.querySelectorAll<HTMLButtonElement>('button')].find(
    (button) => button.textContent?.trim() === 'Add filter',
  )
}

describe('a filter dialog', () => {
  it('shows its controls in a form, and what must stay outside it', async () => {
    await mountOpen({ complete: false })

    expect(document.body.textContent).toContain('Add a filter')
    expect(document.querySelector('form input[name="value"]')).not.toBeNull()
    expect(document.querySelector('form .outside')).toBeNull()
    expect(document.querySelector('.outside')).not.toBeNull()
  })

  it('keeps Add filter off until the filter is complete', async () => {
    await mountOpen({ complete: false })

    expect(addButton()?.disabled).toBe(true)
  })

  it('adds the filter and closes', async () => {
    const onAdd = vi.fn()
    const open = await mountOpen({ complete: true, onAdd })

    document.querySelector('form')?.requestSubmit()
    await nextTick()

    expect(onAdd).toHaveBeenCalledOnce()
    expect(open.value).toBe(false)
  })

  it('says beforehand when adding replaces a filter', async () => {
    await mountOpen({ complete: true, replaces: 'Status' })

    expect(document.body.textContent).toContain('This replaces the filter on Status.')
  })
})
