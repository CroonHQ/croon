import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { useDelayedFlag } from './useDelayedFlag'

describe('useDelayedFlag', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('turns on only after the delay', () => {
    const loading = ref(true)
    const shown = effectScope().run(() => useDelayedFlag(loading, 150))

    vi.advanceTimersByTime(149)
    expect(shown?.value).toBe(false)

    vi.advanceTimersByTime(1)
    expect(shown?.value).toBe(true)
  })

  it('never turns on when the flag goes off in time, and turns off at once', async () => {
    const loading = ref(true)
    const shown = effectScope().run(() => useDelayedFlag(loading, 150))

    loading.value = false
    await nextTick()
    vi.advanceTimersByTime(500)
    expect(shown?.value).toBe(false)

    loading.value = true
    await nextTick()
    vi.advanceTimersByTime(150)
    expect(shown?.value).toBe(true)

    loading.value = false
    await nextTick()
    expect(shown?.value).toBe(false)
  })
})
