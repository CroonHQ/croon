import { describe, expect, it } from 'vitest'
import { nextTheme, useTheme } from './useTheme'
import { nextTick } from 'vue'

describe('useTheme', () => {
  it('applies the theme and keeps a copy for the next visit', async () => {
    const { theme } = useTheme()

    expect(theme.value).toBe('system')
    expect(document.documentElement.dataset.theme).toBeUndefined()

    theme.value = 'dark'
    await nextTick()
    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(localStorage.getItem('croon.theme')).toBe('dark')

    theme.value = 'system'
    await nextTick()
    expect(document.documentElement.dataset.theme).toBeUndefined()
  })

  it('cycles through system, light, and dark', () => {
    expect(nextTheme('system')).toBe('light')
    expect(nextTheme('light')).toBe('dark')
    expect(nextTheme('dark')).toBe('system')
  })
})
