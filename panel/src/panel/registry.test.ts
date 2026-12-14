import { describe, expect, it } from 'vitest'
import { createRegistry } from './registry'

describe('registry', () => {
  it('keeps items in the order they register and finds them by key', () => {
    const registry = createRegistry<{ name: string; size: number }>('Item', (item) => item.name)
    registry.add({ name: 'small', size: 1 })
    registry.add({ name: 'large', size: 9 })

    expect(registry.all().map((item) => item.name)).toEqual(['small', 'large'])
    expect(registry.find('large')?.size).toBe(9)
    expect(registry.find('medium')).toBeUndefined()
  })

  it('refuses a key registered twice', () => {
    const registry = createRegistry<{ name: string }>('Item', (item) => item.name)
    registry.add({ name: 'small' })

    expect(() => registry.add({ name: 'small' })).toThrow('Item "small" is registered twice.')
  })
})
