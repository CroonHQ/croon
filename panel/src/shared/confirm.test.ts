import { describe, expect, it } from 'vitest'
import { confirmationMatches } from './confirm'

describe('confirmationMatches', () => {
  it('matches the same name, ignoring spaces around it', () => {
    expect(confirmationMatches('Articles', 'Articles')).toBe(true)
    expect(confirmationMatches('  Articles ', 'Articles')).toBe(true)
  })

  it('needs the exact name, case included', () => {
    expect(confirmationMatches('articles', 'Articles')).toBe(false)
    expect(confirmationMatches('Article', 'Articles')).toBe(false)
    expect(confirmationMatches('', 'Articles')).toBe(false)
  })

  it('never matches an empty name', () => {
    expect(confirmationMatches('', '')).toBe(false)
    expect(confirmationMatches(' ', ' ')).toBe(false)
  })
})
