import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import SelectInput from './SelectInput.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

const options = [
  { value: 'draft', label: 'Draft' },
  { value: 'final', label: 'Final' },
]

function mount(initial: string | null, required = false) {
  const value = ref<string | null>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(SelectInput, {
        id: 'stage',
        options,
        required,
        modelValue: value.value,
        'onUpdate:modelValue': (next: string | null) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)

  return { value, select: root.querySelector('select') as HTMLSelectElement }
}

describe('a select input', () => {
  it('offers None first, then the options, with the value chosen', () => {
    const { select } = mount('final')

    expect([...select.options].map((option) => [option.value, option.text])).toEqual([
      ['', 'None'],
      ['draft', 'Draft'],
      ['final', 'Final'],
    ])
    expect(select.value).toBe('final')
  })

  it('stores the option chosen, and null for None', async () => {
    const { value, select } = mount(null)

    expect(select.value).toBe('')

    select.value = 'draft'
    select.dispatchEvent(new Event('change'))
    expect(value.value).toBe('draft')

    await nextTick()
    select.value = ''
    select.dispatchEvent(new Event('change'))
    expect(value.value).toBeNull()
  })

  it('leaves out None when a value is required', () => {
    const { select } = mount('draft', true)

    expect([...select.options].map((option) => option.textContent?.trim())).toEqual([
      'Draft',
      'Final',
    ])
  })
})
