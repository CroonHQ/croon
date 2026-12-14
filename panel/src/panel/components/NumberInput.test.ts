import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import NumberInput from './NumberInput.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

function mount(props: Record<string, unknown>, initial: number | null = null) {
  const value = ref<number | null>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(NumberInput, {
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: number | null) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)

  return { value, input: root.querySelector('input') as HTMLInputElement }
}

describe('a number input', () => {
  it('takes any number unless a step is given, within its range', () => {
    expect(mount({}).input.step).toBe('any')
    app?.unmount()

    const { input } = mount({ id: 'price', step: 1, min: 0, max: 10 }, 3)

    expect(input.type).toBe('number')
    expect(input.value).toBe('3')
    expect(input.step).toBe('1')
    expect(input.min).toBe('0')
    expect(input.max).toBe('10')
  })

  it('stores a number, and null once emptied', () => {
    const { value, input } = mount({})

    input.value = '2.5'
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBe(2.5)

    input.value = ''
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBeNull()
  })
})
