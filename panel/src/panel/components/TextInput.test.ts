import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import TextInput from './TextInput.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

function mount(props: Record<string, unknown>, initial: string | null = null) {
  const value = ref<string | null>(initial)
  const root = document.createElement('div')
  app = createApp({
    render: () =>
      h(TextInput, {
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: string | null) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)

  return { value, input: root.querySelector('input') as HTMLInputElement }
}

describe('a text input', () => {
  it('shows its value and passes on its limits, type, and description', () => {
    const { input } = mount(
      { id: 'title', type: 'email', maxlength: 80, describedBy: 'title-hint', invalid: true },
      'ada@example.com',
    )

    expect(input.id).toBe('title')
    expect(input.type).toBe('email')
    expect(input.value).toBe('ada@example.com')
    expect(input.maxLength).toBe(80)
    expect(input.getAttribute('aria-describedby')).toBe('title-hint')
    expect(input.getAttribute('aria-invalid')).toBe('true')
  })

  it('stores what is typed, and null once emptied', async () => {
    const { value, input } = mount({ placeholder: 'A title' })

    expect(input.type).toBe('text')
    expect(input.placeholder).toBe('A title')

    input.value = 'Hello'
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBe('Hello')

    input.value = ''
    input.dispatchEvent(new Event('input'))
    await nextTick()
    expect(value.value).toBeNull()
  })
})
