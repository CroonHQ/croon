import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import AppTooltip from './AppTooltip.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
  document.body.innerHTML = ''
})

function mount(truncated = false): { button: HTMLButtonElement; tip: HTMLElement } {
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({
    render: () =>
      h(
        AppTooltip,
        { text: 'Last saved at 10:00', truncated },
        {
          default: ({ id }: { id: string }) =>
            h('button', { type: 'button', 'aria-describedby': id }, 'Saved'),
        },
      ),
  })
  app.mount(root)
  const button = root.querySelector('button') as HTMLButtonElement
  const id = button.getAttribute('aria-describedby') ?? ''

  return { button, tip: document.getElementById(id) as HTMLElement }
}

const shown = (tip: HTMLElement): boolean => tip.classList.contains('app-tooltip__text--shown')

describe('a tooltip', () => {
  it('describes its trigger from the page body, hidden from screen readers itself', () => {
    const { tip } = mount()

    expect(tip.parentElement).toBe(document.body)
    expect(tip.textContent?.trim()).toBe('Last saved at 10:00')
    expect(tip.getAttribute('aria-hidden')).toBe('true')
    expect(shown(tip)).toBe(false)
  })

  it('shows on hover and on focus, and hides when they leave or the page scrolls', async () => {
    const { button, tip } = mount()

    button.parentElement?.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    button.parentElement?.dispatchEvent(new MouseEvent('mouseleave'))
    await nextTick()
    expect(shown(tip)).toBe(false)

    button.dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    window.dispatchEvent(new Event('scroll'))
    await nextTick()
    expect(shown(tip)).toBe(false)
  })

  it('shows only while the text is cut short when it repeats the text', async () => {
    const { button, tip } = mount(true)

    button.parentElement?.dispatchEvent(new MouseEvent('mouseenter'))
    await nextTick()
    expect(shown(tip)).toBe(false)
    button.parentElement?.dispatchEvent(new MouseEvent('mouseleave'))

    Object.defineProperty(button, 'scrollWidth', { value: 120 })
    Object.defineProperty(button, 'clientWidth', { value: 80 })
    button.parentElement?.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
  })

  it('keeps Escape when the pointer showed it, and lets it through when the focus did', async () => {
    const { button, tip } = mount()
    const outside = vi.fn()
    document.body.addEventListener('keydown', outside)

    button.parentElement?.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    button.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await nextTick()
    expect(shown(tip)).toBe(false)
    expect(outside).not.toHaveBeenCalled()

    button.dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    button.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await nextTick()
    expect(shown(tip)).toBe(false)
    expect(outside).toHaveBeenCalledOnce()
  })

  it('hides on Escape while the pointer is over it, wherever the focus is', async () => {
    const { button, tip } = mount()

    button.parentElement?.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await nextTick()
    expect(shown(tip)).toBe(false)
  })

  it('hides when its trigger is pressed, so what the press opens gets the next Escape', async () => {
    const { button, tip } = mount()
    const outside = vi.fn()
    document.body.addEventListener('keydown', outside)
    const wrapper = button.parentElement as HTMLElement

    wrapper.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
    button.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    button.dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
    await nextTick()
    expect(shown(tip)).toBe(false)
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(outside).toHaveBeenCalledOnce()

    wrapper.dispatchEvent(new MouseEvent('mouseleave'))
    wrapper.dispatchEvent(new MouseEvent('mouseenter'))
    await vi.waitFor(() => expect(shown(tip)).toBe(true))
  })
})
