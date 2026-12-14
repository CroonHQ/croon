import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref, type Ref } from 'vue'
import { STICKY_TABS_TOP, useStickyTabsOffset } from './useStickyTabsOffset'

describe('useStickyTabsOffset', () => {
  let resize: () => void
  const disconnect = vi.fn()
  let height = 44

  beforeEach(() => {
    vi.stubGlobal(
      'ResizeObserver',
      class {
        constructor(callback: () => void) {
          resize = callback
        }
        observe(): void {}
        disconnect = disconnect
      },
    )
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  function setup(): { owner: HTMLElement; row: Ref<HTMLElement | null> } {
    const owner = document.createElement('div')
    const row = document.createElement('div')

    vi.spyOn(row, 'getBoundingClientRect').mockImplementation(
      () => ({ height }) as unknown as DOMRect,
    )

    return { owner, row: ref(row) }
  }

  it('sets the height of the row above the tabs, and follows it', async () => {
    const { owner, row } = setup()

    useStickyTabsOffset(ref(owner), () => row.value)
    await nextTick()
    expect(owner.style.getPropertyValue(STICKY_TABS_TOP)).toBe('44px')

    height = 60
    resize()
    expect(owner.style.getPropertyValue(STICKY_TABS_TOP)).toBe('60px')
  })

  it('leaves the tabs at the top when there is no row', async () => {
    const { owner, row } = setup()

    useStickyTabsOffset(ref(owner), () => row.value)
    await nextTick()
    row.value = null
    await nextTick()
    expect(owner.style.getPropertyValue(STICKY_TABS_TOP)).toBe('')
  })

  it('stops observing and clears the offset when its scope ends', async () => {
    const { owner, row } = setup()
    const scope = effectScope()

    scope.run(() => useStickyTabsOffset(ref(owner), () => row.value))
    await nextTick()
    scope.stop()

    expect(disconnect).toHaveBeenCalledOnce()
    expect(owner.style.getPropertyValue(STICKY_TABS_TOP)).toBe('')
  })
})
