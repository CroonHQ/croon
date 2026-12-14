import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { utcToZonedInput, zonedInputToUtc } from '../../shared/dates'
import { i18n } from '../../shared/i18n'
import { useDateFormat } from '../preferences/usePreferences'
import DateTimeInput from './DateTimeInput.vue'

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
      h(DateTimeInput, {
        ...props,
        modelValue: value.value,
        'onUpdate:modelValue': (next: string | null) => (value.value = next),
      }),
  })
  app.use(i18n).mount(root)

  return { value, input: root.querySelector('input') as HTMLInputElement }
}

describe('a date and time input', () => {
  it('edits a moment in the person’s time zone and stores it in UTC', async () => {
    const zone = useDateFormat().display.value.timeZone
    const { value, input } = mount({ id: 'when', includeTime: true }, '2026-03-01T09:30:00Z')

    expect(input.type).toBe('datetime-local')
    expect(
      document.getElementById(input.getAttribute('aria-describedby') ?? '')?.textContent,
    ).toContain(zone)
    expect(input.value).toBe(utcToZonedInput('2026-03-01T09:30:00Z', zone))

    input.value = '2026-04-02T18:15'
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBe(zonedInputToUtc('2026-04-02T18:15', zone))

    await nextTick()
    input.value = ''
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBeNull()
  })

  it('stores a date alone as typed by default', () => {
    const { value, input } = mount({}, '2026-03-01')

    expect(input.type).toBe('date')
    expect(input.hasAttribute('aria-describedby')).toBe(false)
    expect(input.value).toBe('2026-03-01')

    input.value = '2026-05-09'
    input.dispatchEvent(new Event('input'))
    expect(value.value).toBe('2026-05-09')
  })
})
