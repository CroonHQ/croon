import { afterEach, describe, expect, it, vi } from 'vitest'
import { CLASSIC_SCROLLBARS, markClassicScrollbars } from './scrollbars'

/** jsdom lays nothing out, so the probe's scrollbar is given its width here. */
function scrollbarWidth(width: number): void {
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(100)
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(100 - width)
}

describe('markClassicScrollbars', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    document.documentElement.classList.remove(CLASSIC_SCROLLBARS)
  })

  it('marks the document when scrollbars take room', () => {
    scrollbarWidth(15)
    markClassicScrollbars()

    expect(document.documentElement.classList.contains(CLASSIC_SCROLLBARS)).toBe(true)
  })

  it('leaves overlay scrollbars to the system', () => {
    scrollbarWidth(0)
    markClassicScrollbars()

    expect(document.documentElement.classList.contains(CLASSIC_SCROLLBARS)).toBe(false)
  })

  it('removes the probe it measures with', () => {
    scrollbarWidth(15)
    const before = document.documentElement.children.length
    markClassicScrollbars()

    expect(document.documentElement.children.length).toBe(before)
  })
})
