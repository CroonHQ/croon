import { describe, expect, it } from 'vitest'
import { originLabel } from './typeOrigin'

describe('originLabel', () => {
  it('names Croon Pro by its product name and an extension by its own', () => {
    expect(originLabel('pro')).toBe('Pro')
    expect(originLabel('acme')).toBe('acme')
  })
})
