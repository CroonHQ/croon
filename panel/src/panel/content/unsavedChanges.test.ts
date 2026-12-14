import { describe, expect, it } from 'vitest'
import { changedKeys, isKeyInLocale, snapshot } from './unsavedChanges'

const fields = [
  { apiKey: 'title', localized: true },
  { apiKey: 'price', localized: false },
  { apiKey: 'tags', localized: false },
  { apiKey: 'location', localized: false },
]

const saved = {
  title: { ca: 'Hola', en: 'Hello' },
  price: 10,
  tags: ['red'],
  location: { latitude: 41.4, longitude: 2.2 },
}

describe('changedKeys', () => {
  it('finds no change in the values as saved', () => {
    expect(changedKeys(fields, saved, snapshot(saved))).toEqual([])
  })

  it('keys shared values by API name and translated ones by language', () => {
    const current = { ...saved, title: { ca: 'Hola', en: 'Hi' }, price: 12 }

    expect(changedKeys(fields, saved, current)).toEqual(['title.en', 'price'])
  })

  it('counts a language added or emptied as a change', () => {
    expect(
      changedKeys(fields, saved, { ...saved, title: { ca: 'Hola', en: 'Hello', es: 'Hola' } }),
    ).toEqual(['title.es'])
    expect(changedKeys(fields, saved, { ...saved, title: { ca: 'Hola' } })).toEqual(['title.en'])
  })

  it('treats empty text, empty lists, and missing values as no value', () => {
    const empty = { title: {}, price: null, tags: [], location: null }

    expect(
      changedKeys(fields, empty, { title: { ca: '' }, tags: null, location: undefined }),
    ).toEqual([])
    expect(changedKeys(fields, { ...saved, tags: [] }, { ...saved, tags: null })).toEqual([])
  })

  it('compares what is inside a value exactly', () => {
    const data = [{ apiKey: 'data', localized: false }]

    expect(changedKeys(data, { data: { a: 1, b: [] } }, { data: { a: 1, b: [] } })).toEqual([])
    expect(changedKeys(data, { data: { a: 1, b: 2 } }, { data: { b: 2, a: 1 } })).toEqual(['data'])
    expect(changedKeys(data, { data: { a: [] } }, { data: { a: null } })).toEqual(['data'])
    expect(
      changedKeys(fields, { ...saved, tags: ['red', 'blue'] }, { ...saved, tags: ['blue', 'red'] }),
    ).toEqual(['tags'])
  })
})

describe('isKeyInLocale', () => {
  it('tells the language of a change or an error', () => {
    expect(isKeyInLocale('title.en', 'en')).toBe(true)
    expect(isKeyInLocale('title.en', 'ca')).toBe(false)
    expect(isKeyInLocale('price', 'en')).toBe(false)
    expect(isKeyInLocale('sections.en.0.title', 'en')).toBe(true)
    expect(isKeyInLocale('sections.0.en', 'en')).toBe(false)
  })
})

describe('snapshot', () => {
  it('keeps the values as they were', () => {
    const values: Record<string, unknown> = { tags: ['red'] }
    const copy = snapshot(values)
    ;(values.tags as string[]).push('blue')

    expect(copy).toEqual({ tags: ['red'] })
  })
})
