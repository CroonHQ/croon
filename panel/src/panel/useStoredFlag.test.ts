import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { useStoredFlag } from './useStoredFlag'

describe('useStoredFlag', () => {
  afterEach(() => {
    localStorage.clear()
    vi.restoreAllMocks()
  })

  it('starts from the initial value and remembers changes', async () => {
    const flag = useStoredFlag('croon.test', true)

    expect(flag.value).toBe(true)

    flag.value = false
    await nextTick()
    expect(localStorage.getItem('croon.test')).toBe('false')
    expect(useStoredFlag('croon.test', true).value).toBe(false)
  })

  it('works without storage', async () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('Blocked')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('Blocked')
    })

    const flag = useStoredFlag('croon.test', false)
    flag.value = true
    await nextTick()

    expect(flag.value).toBe(true)
  })
})
