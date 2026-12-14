import { describe, expect, it } from 'vitest'
import { needsValue, startingValue } from './fieldTypes'

describe('field types', () => {
  it('never asks a yes or no for a value, even one a schema file marks required', () => {
    expect(needsValue({ type: 'boolean', required: true })).toBe(false)
    expect(needsValue({ type: 'text', required: true })).toBe(true)
    expect(needsValue({ type: 'text', required: false })).toBe(false)
  })

  it('starts a field at its default, or a yes or no at no', () => {
    expect(startingValue({ type: 'boolean', default: null })).toBe(false)
    expect(startingValue({ type: 'boolean', default: true })).toBe(true)
    expect(startingValue({ type: 'text', default: null })).toBeNull()
    expect(startingValue({ type: 'text', default: 'Hello' })).toBe('Hello')
  })
})
