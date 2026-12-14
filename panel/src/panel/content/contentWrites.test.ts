import { describe, expect, it } from 'vitest'
import { isContentWrite } from './contentWrites'

describe('isContentWrite', () => {
  it('accepts operations that change records or languages', () => {
    expect(isContentWrite('records.update')).toBe(true)
    expect(isContentWrite('records.publish')).toBe(true)
    expect(isContentWrite('records.publishMany')).toBe(true)
    expect(isContentWrite('records.unpublish')).toBe(true)
    expect(isContentWrite('records.delete')).toBe(true)
    expect(isContentWrite('locales.update')).toBe(true)
  })

  it('ignores reads', () => {
    expect(isContentWrite('records.list')).toBe(false)
    expect(isContentWrite('records.get')).toBe(false)
    expect(isContentWrite('records.pending')).toBe(false)
    expect(isContentWrite('deploys.status')).toBe(false)
  })
})
