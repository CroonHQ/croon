import { describe, expect, it } from 'vitest'
import cases from './slugCases.json'
import { SLUG_MAXIMUM_LENGTH, slugify } from './slugify'

const SLUG = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

describe('slugify', () => {
  // The server's Slugifier is tested with the same cases.
  it.each(cases as [string, string][])('makes %j into %j', (text, slug) => {
    expect(slugify(text)).toBe(slug)
  })

  it('stops at the longest slug without ending in a hyphen', () => {
    const slug = slugify(`${'a'.repeat(SLUG_MAXIMUM_LENGTH - 1)} b`)

    expect(slug).toBe('a'.repeat(SLUG_MAXIMUM_LENGTH - 1))
    expect(slugify('word '.repeat(100)).length).toBeLessThanOrEqual(SLUG_MAXIMUM_LENGTH)
    expect(slugify('word '.repeat(100))).toMatch(SLUG)
  })
})
