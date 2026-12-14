import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { useStoredChoice } from './useStoredChoice'

const CHOICES = ['grid', 'list'] as const

describe('useStoredChoice', () => {
  afterEach(() => {
    localStorage.clear()
    vi.restoreAllMocks()
  })

  it('starts from the initial value and remembers changes', async () => {
    const choice = useStoredChoice('croon.test', CHOICES, 'grid')

    expect(choice.value).toBe('grid')

    choice.value = 'list'
    await nextTick()
    expect(localStorage.getItem('croon.test')).toBe('list')
    expect(useStoredChoice('croon.test', CHOICES, 'grid').value).toBe('list')
  })

  it('ignores a stored value that is no longer a choice', () => {
    localStorage.setItem('croon.test', 'table')

    expect(useStoredChoice('croon.test', CHOICES, 'grid').value).toBe('grid')
  })

  it('works without storage', async () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('Blocked')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('Blocked')
    })

    const choice = useStoredChoice('croon.test', CHOICES, 'grid')
    choice.value = 'list'
    await nextTick()

    expect(choice.value).toBe('list')
  })
})
