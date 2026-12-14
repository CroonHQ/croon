import { describe, expect, it } from 'vitest'
import { localeName, newlyPublic, withPublicPrimary } from './locales'

describe('localeName', () => {
  it.each([
    ['ca', 'Català'],
    ['es', 'Español'],
    ['en', 'English'],
    ['pt-BR', 'Português (Brasil)'],
  ])('names %j as %j', (code, name) => {
    expect(localeName(code)).toBe(name)
  })

  it('falls back to the code', () => {
    expect(localeName('not a code')).toBe('not a code')
  })
})

describe('withPublicPrimary', () => {
  it('makes the first language public and leaves the others', () => {
    expect(
      withPublicPrimary([
        { code: 'ca', name: 'Català', status: 'hidden' },
        { code: 'es', name: 'Español', status: 'hidden' },
      ]),
    ).toEqual([
      { code: 'ca', name: 'Català', status: 'public' },
      { code: 'es', name: 'Español', status: 'hidden' },
    ])
  })
})

describe('newlyPublic', () => {
  it('lists hidden languages made public and new public ones', () => {
    const stored = [
      { code: 'ca', name: 'Català', status: 'public' as const },
      { code: 'en', name: 'English', status: 'hidden' as const },
      { code: 'es', name: 'Español', status: 'hidden' as const },
    ]
    const next = [
      { code: 'ca', name: 'Català', status: 'public' as const },
      { code: 'en', name: 'English', status: 'public' as const },
      { code: 'es', name: 'Español', status: 'hidden' as const },
      { code: 'fr', name: 'Français', status: 'public' as const },
      { code: 'it', name: 'Italiano', status: 'hidden' as const },
    ]

    expect(newlyPublic(stored, next).map((locale) => locale.code)).toEqual(['en', 'fr'])
  })
})
