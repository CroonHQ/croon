import { describe, expect, it } from 'vitest'
import type { Field, Model } from '../schema/types'
import {
  ariaSortOf,
  columnSortFrom,
  formatColumnSort,
  nextColumnSort,
  sortKeyOf,
  sortsByColumn,
  titleSortKey,
} from './columnSort'

const field = (apiKey: string, type: Field['type']): Field => ({
  id: `f_${apiKey}`,
  apiKey,
  type,
  label: apiKey,
  required: false,
  localized: false,
  default: null,
  settings: {},
  validations: {},
  presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
})

const model: Model = {
  id: 'm_articles',
  apiKey: 'articles',
  kind: 'collection',
  label: 'Articles',
  description: '',
  publicRead: false,
  fields: [
    field('heading', 'text'),
    field('price', 'number'),
    field('author', 'relation'),
    field('place', 'location'),
  ],
}

describe('sort keys', () => {
  it('sorts by the columns whose values sort, by API name', () => {
    expect(sortKeyOf(model, model.fields[1])).toBe('price')
    expect(sortKeyOf(model, model.fields[2])).toBeNull()
    expect(sortKeyOf(model, model.fields[3])).toBeNull()
    expect(sortKeyOf(model, undefined)).toBeNull()
  })

  it('sorts the title column by the field records are named after', () => {
    expect(titleSortKey(model)).toBe('heading')
    expect(titleSortKey({ ...model, titleField: 'f_price' })).toBe('price')
    expect(titleSortKey({ ...model, fields: [field('place', 'location')] })).toBeNull()
  })
})

describe('columnSortFrom', () => {
  it('reads a sort the model can take from the page address', () => {
    expect(columnSortFrom('price', model)).toEqual({ key: 'price', descending: false })
    expect(columnSortFrom('-updatedAt', model)).toEqual({ key: 'updatedAt', descending: true })
    expect(columnSortFrom(['-heading'], model)).toEqual({ key: 'heading', descending: true })
  })

  it('ignores what the model cannot sort by, so an old link shows the default order', () => {
    expect(columnSortFrom('author', model)).toBeNull()
    expect(columnSortFrom('missing', model)).toBeNull()
    expect(columnSortFrom('', model)).toBeNull()
    expect(columnSortFrom(undefined, model)).toBeNull()
    expect(columnSortFrom(null, model)).toBeNull()
  })
})

describe('sortsByColumn', () => {
  it('sorts by columns except in a manual order, which the list always shows', () => {
    expect(sortsByColumn(model)).toBe(true)
    expect(sortsByColumn({ defaultOrder: { by: 'title', direction: 'asc' } })).toBe(true)
    expect(sortsByColumn({ defaultOrder: { by: 'manual' } })).toBe(false)
    expect(columnSortFrom('price', { ...model, defaultOrder: { by: 'manual' } })).toBeNull()
  })
})

describe('nextColumnSort', () => {
  it('goes ascending, descending, then back to the default order', () => {
    const ascending = nextColumnSort(null, 'price')
    const descending = nextColumnSort(ascending, 'price')

    expect(ascending).toEqual({ key: 'price', descending: false })
    expect(descending).toEqual({ key: 'price', descending: true })
    expect(nextColumnSort(descending, 'price')).toBeNull()
  })

  it('starts ascending on another column', () => {
    expect(nextColumnSort({ key: 'price', descending: true }, 'heading')).toEqual({
      key: 'heading',
      descending: false,
    })
  })
})

describe('formatColumnSort and ariaSortOf', () => {
  it('writes the sort as the address and records.list take it', () => {
    expect(formatColumnSort({ key: 'price', descending: false })).toBe('price')
    expect(formatColumnSort({ key: 'price', descending: true })).toBe('-price')
    expect(formatColumnSort(null)).toBeUndefined()
  })

  it('tells screen readers which column sorts the list, and how', () => {
    expect(ariaSortOf({ key: 'price', descending: false }, 'price')).toBe('ascending')
    expect(ariaSortOf({ key: 'price', descending: true }, 'price')).toBe('descending')
    expect(ariaSortOf({ key: 'price', descending: true }, 'heading')).toBe('none')
    expect(ariaSortOf(null, 'price')).toBe('none')
  })
})
