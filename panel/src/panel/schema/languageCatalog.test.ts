import { describe, expect, it } from 'vitest'
import {
  customLanguageCode,
  LANGUAGE_CODES,
  languageOption,
  languageOptions,
  searchLanguages,
  typedLanguageCode,
} from './languageCatalog'
import { languageName, LOCALE_PATTERN } from './locales'

describe('the language catalogue', () => {
  it('lists each code once, every one accepted by the server', () => {
    expect(new Set(LANGUAGE_CODES).size).toBe(LANGUAGE_CODES.length)

    for (const code of LANGUAGE_CODES) {
      expect(code, code).toMatch(LOCALE_PATTERN)
    }
  })

  it('knows a name for every code', () => {
    for (const code of LANGUAGE_CODES) {
      expect(languageName(code, 'en'), code).not.toBe(code)
    }
  })

  it('labels a language with its name, its own name when different, and its code', () => {
    expect(languageOption('ca', 'en').label).toBe('Catalan — Català · ca')
    expect(languageOption('es-MX', 'en').label).toBe('Spanish (Mexico) — Español (México) · es-MX')
    expect(languageOption('en-GB', 'en').label).toBe('English (United Kingdom) · en-GB')
    expect(languageOption('ca', 'en').endonym).toBe('Català')
    expect(languageOption('en-GB', 'en').endonym).toBeNull()
  })

  it('falls back to the code for a name it cannot make', () => {
    expect(languageName('not a code', 'en')).toBe('not a code')
  })

  it('leaves out the given codes and sorts by name', () => {
    const options = languageOptions(['ca', 'en'], 'en')
    const codes = options.map((option) => option.code)

    expect(codes).not.toContain('ca')
    expect(codes).not.toContain('en')
    expect(codes).toContain('en-GB')
    expect(codes.indexOf('fr')).toBeLessThan(codes.indexOf('de'))
  })

  it('finds a language by either name or code, ignoring case and accents', () => {
    const options = [languageOption('ca', 'en'), languageOption('es-MX', 'en')]
    const codes = (query: string): string[] =>
      searchLanguages(options, query).map((option) => option.code)

    for (const query of ['catal', 'CATALÀ', 'catala', 'CA']) {
      expect(codes(query), query).toEqual(['ca'])
    }

    for (const query of ['mexico', 'es-mx', 'espanol']) {
      expect(codes(query), query).toEqual(['es-MX'])
    }

    expect(codes('french')).toEqual([])
  })

  it('lists the language with the typed code first, then names starting with it', () => {
    const options = languageOptions([], 'en')
    const codes = (query: string): string[] =>
      searchLanguages(options, query).map((option) => option.code)

    expect(searchLanguages(options, '')).toBe(options)
    expect(codes('fr').slice(0, 2)).toEqual(['fr', 'fr-BE'])
    expect(codes('fr')).toContain('af')
    expect(codes('fr').indexOf('af')).toBeGreaterThan(codes('fr').indexOf('fr-FR'))
    expect(codes('catala')).toEqual(['ca'])
    expect(codes('xyzzy')).toEqual([])
  })

  it('finds a language by a former code', () => {
    const options = languageOptions([], 'en')
    const first = (query: string): string | undefined => searchLanguages(options, query)[0]?.code

    expect(first('iw')).toBe('he')
    expect(first('in')).toBe('id')
    expect(first('tl')).toBe('fil')
    expect(first('mo')).toBe('ro')
  })

  it('names and sorts the catalogue once per display language', () => {
    expect(languageOptions([], 'en')[0]).toBe(languageOptions(['ca'], 'en')[0])
  })

  it('offers a typed code only while no language starts with it', () => {
    expect(customLanguageCode('tlh', [], 'en')).toBe('tlh')
    expect(customLanguageCode('TLH', [], 'en')).toBe('tlh')
    expect(customLanguageCode('tlh', ['tlh'], 'en')).toBeNull()
    expect(customLanguageCode('ca', [], 'en')).toBeNull()
    expect(customLanguageCode('iw', [], 'en')).toBeNull()

    for (const query of ['cat', 'esp', 'ger', 'fre']) {
      expect(customLanguageCode(query, [], 'en'), query).toBeNull()
    }
  })

  it('reads a typed code in its canonical case when the server accepts it', () => {
    expect(typedLanguageCode('pt-br')).toBe('pt-BR')
    expect(typedLanguageCode(' tlh ')).toBe('tlh')
    expect(typedLanguageCode('sr-latn-rs')).toBe('sr-Latn-RS')
    expect(typedLanguageCode('es-419')).toBeNull()
    expect(typedLanguageCode('catalan')).toBeNull()
    expect(typedLanguageCode('not a code')).toBeNull()
    expect(typedLanguageCode('')).toBeNull()
  })
})
