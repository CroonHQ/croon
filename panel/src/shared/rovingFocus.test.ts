import { describe, expect, it } from 'vitest'
import { rovingIndex } from './rovingFocus'

describe('rovingIndex', () => {
  it.each([
    ['ArrowRight', 0, 'horizontal', 1],
    ['ArrowRight', 3, 'horizontal', 0],
    ['ArrowLeft', 0, 'horizontal', 3],
    ['ArrowDown', 1, 'horizontal', undefined],
    ['ArrowDown', 1, 'both', 2],
    ['ArrowUp', 0, 'both', 3],
    ['Home', 2, 'horizontal', 0],
    ['End', 0, 'both', 3],
    ['Enter', 0, 'both', undefined],
  ] as const)('%s from %i (%s) goes to %s', (key, current, orientation, next) => {
    expect(rovingIndex(key, current, 4, orientation)).toBe(next)
  })

  it('does nothing without items', () => {
    expect(rovingIndex('ArrowRight', 0, 0, 'both')).toBeUndefined()
  })
})
