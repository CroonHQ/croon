import { afterEach, describe, expect, it, vi } from 'vitest'
import { FIELDS, firstFocusable } from './focus'

/** jsdom lays nothing out, so every element is shown unless marked `data-hidden`. */
function shown(): void {
  vi.spyOn(HTMLElement.prototype, 'getClientRects').mockImplementation(function (
    this: HTMLElement,
  ) {
    return (this.hasAttribute('data-hidden') ? [] : [{}]) as unknown as DOMRectList
  })
}

describe('firstFocusable', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('finds the first field that can take focus, skipping hidden and disabled ones', () => {
    shown()
    const root = document.createElement('div')
    root.innerHTML = `
      <input type="hidden" name="a">
      <input name="b" disabled>
      <input name="c" data-hidden>
      <button>Go</button>
      <textarea name="d"></textarea>`

    expect(firstFocusable(root, FIELDS)?.getAttribute('name')).toBe('d')
    expect(firstFocusable(root, 'button')?.textContent).toBe('Go')
  })

  it('leaves out what `except` matches', () => {
    shown()
    const root = document.createElement('div')
    root.innerHTML = '<button class="close">×</button><button>Cancel</button>'

    expect(firstFocusable(root, 'button', '.close')?.textContent).toBe('Cancel')
    expect(firstFocusable(root, 'select')).toBeUndefined()
  })
})
