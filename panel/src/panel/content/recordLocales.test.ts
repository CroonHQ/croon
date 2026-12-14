import { describe, expect, it } from 'vitest'
import type { Field } from '../schema/types'
import {
  addLocaleProblem,
  addableLocales,
  displayLocale,
  localesOf,
  newRecordLocales,
} from './recordLocales'

const project = ['ca', 'en', 'es']

describe('localesOf', () => {
  it('follows every language of the project, or the record’s own list', () => {
    expect(localesOf({ locales: null }, project)).toEqual(project)
    expect(localesOf({ locales: ['en'] }, project)).toEqual(['en'])
  })
})

describe('newRecordLocales', () => {
  it('starts with every language, or only the primary one', () => {
    expect(newRecordLocales({}, project)).toEqual(project)
    expect(newRecordLocales({ newRecordLocales: 'all' }, project)).toEqual(project)
    expect(newRecordLocales({ newRecordLocales: 'primary' }, project)).toEqual(['ca'])
  })
})

describe('addableLocales', () => {
  it('offers the project’s other languages, in project order', () => {
    expect(addableLocales(['en'], project)).toEqual(['ca', 'es'])
    expect(addableLocales(project, project)).toEqual([])
  })
})

describe('addLocaleProblem', () => {
  const code = { apiKey: 'code', label: 'Code' } as Field

  it('names the unique field and the language a copied value clashes in', () => {
    expect(addLocaleProblem({ 'code.es': 'not_unique' }, [code])).toEqual({
      kind: 'notUnique',
      field: code,
      locale: 'es',
    })
  })

  it('tells a language the record already has from one that is gone', () => {
    expect(addLocaleProblem({ locale: 'duplicate' }, [code])).toEqual({ kind: 'duplicate' })
    expect(addLocaleProblem({ locale: 'unknown_locale' }, [code])).toEqual({ kind: 'unknown' })
    expect(addLocaleProblem({ copyFrom: 'unknown_locale' }, [code])).toEqual({ kind: 'unknown' })
  })

  it('leaves other errors to the form', () => {
    expect(addLocaleProblem({ title: 'required' }, [code])).toBeUndefined()
    expect(addLocaleProblem({ 'gone.es': 'not_unique' }, [code])).toBeUndefined()
  })
})

describe('displayLocale', () => {
  it('names a record in the primary language, or else in its first language', () => {
    expect(displayLocale(null, 'ca')).toBe('ca')
    expect(displayLocale(['ca', 'en'], 'ca')).toBe('ca')
    expect(displayLocale(['en', 'es'], 'ca')).toBe('en')
  })
})
