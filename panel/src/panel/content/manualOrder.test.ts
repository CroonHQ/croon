import { describe, expect, it } from 'vitest'
import { placeOf, reorderMode } from './manualOrder'

describe('reorderMode', () => {
  const ready = {
    manual: true,
    canEdit: true,
    converting: false,
    searching: false,
    filtering: false,
  }

  it('lets people drag records only in a manual order they may edit', () => {
    expect(reorderMode(ready)).toBe('ready')
    expect(reorderMode({ ...ready, manual: false })).toBe('off')
    expect(reorderMode({ ...ready, canEdit: false })).toBe('off')
    expect(reorderMode({ ...ready, converting: true })).toBe('off')
  })

  it('waits for the search to clear, since a search hides part of the order', () => {
    expect(reorderMode({ ...ready, searching: true })).toBe('searching')
    expect(reorderMode({ ...ready, searching: true, canEdit: false })).toBe('off')
  })

  it('waits for the filters to clear too, after the search', () => {
    expect(reorderMode({ ...ready, filtering: true })).toBe('filtering')
    expect(reorderMode({ ...ready, filtering: true, searching: true })).toBe('searching')
    expect(reorderMode({ ...ready, filtering: true, manual: false })).toBe('off')
  })
})

describe('placeOf', () => {
  it('names the record a moved one comes right after', () => {
    expect(placeOf(['a', 'b', 'c'], 'c')).toBe('b')
    expect(placeOf(['a', 'b', 'c'], 'b')).toBe('a')
  })

  it('places the first record first, and nothing for a record not listed', () => {
    expect(placeOf(['a', 'b'], 'a')).toBeNull()
    expect(placeOf(['a', 'b'], 'z')).toBeUndefined()
  })
})
