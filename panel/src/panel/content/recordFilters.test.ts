import { describe, expect, it } from 'vitest'
import type { LocationQuery } from 'vue-router'
import type { Field, Model } from '../schema/types'
import {
  addFilter,
  apiFilter,
  filterKindOf,
  filtersFrom,
  filterTargets,
  isComplete,
  operatorsFor,
  SAMPLES_QUERY,
  valueCountOf,
  withFilters,
  type RecordFilter,
} from './recordFilters'

const field = (apiKey: string, type: Field['type'], settings: Field['settings'] = {}): Field => ({
  id: `f_${apiKey}`,
  apiKey,
  type,
  label: apiKey,
  required: false,
  localized: false,
  default: null,
  settings,
  validations: {},
  presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
})

const RECORD = '019a8b7c-0000-7000-8000-000000000001'

const model: Pick<Model, 'fields'> = {
  fields: [
    field('heading', 'text'),
    field('body', 'longText'),
    field('price', 'number'),
    field('featured', 'boolean'),
    field('state', 'select', { options: [{ value: 'open', label: 'Open' }] }),
    field('tags', 'multiSelect', { options: [{ value: 'red', label: 'Red' }] }),
    field('day', 'dateTime', { includeTime: false }),
    field('starts', 'dateTime', { includeTime: true }),
    field('author', 'relation', { models: ['m_people'] }),
    field('related', 'relations', { models: ['m_people'] }),
    field('more', 'link', { models: ['m_people'] }),
    field('path', 'link', { models: [] }),
    field('cover', 'media'),
    field('place', 'location'),
    field('colour', 'color'),
  ],
}

describe('filterTargets', () => {
  it('offers the status and record dates, then the fields whose values filter', () => {
    expect(filterTargets(model).map((target) => `${target.key}:${target.kind}`)).toEqual([
      'status:status',
      'sample:sample',
      'createdAt:recordDate',
      'updatedAt:recordDate',
      'heading:text',
      'price:number',
      'featured:boolean',
      'state:select',
      'tags:multiSelect',
      'day:date',
      'starts:date',
      'author:relation',
      'related:relations',
      'more:relation',
      'cover:media',
    ])
  })

  it('reads a field named like a record date as the date', () => {
    const named = { fields: [field('createdAt', 'text')] }

    expect(filterTargets(named).filter((target) => target.key === 'createdAt')).toEqual([
      { key: 'createdAt', kind: 'recordDate' },
    ])
  })

  it('leaves the record property out when a field is named `sample`', () => {
    const targets = filterTargets({ fields: [field('sample', 'text')] })

    expect(targets.filter((target) => target.key === 'sample')).toMatchObject([{ kind: 'text' }])
  })

  it('asks for samples, or for everything else, in the address and from the server', () => {
    const filters = filtersFrom(SAMPLES_QUERY as LocationQuery, model)
    const others = [{ key: 'sample', operator: 'no' as const, value: '' }]

    expect(filters).toEqual([{ key: 'sample', operator: 'yes', value: '' }])
    expect(apiFilter(filters, model, 'UTC')).toEqual({ sample: { eq: 'true' } })
    expect(apiFilter(others, model, 'UTC')).toEqual({ sample: { eq: 'false' } })
  })

  it('filters slugs, emails, and addresses as text, and galleries as media', () => {
    for (const type of ['slug', 'email', 'url'] as const) {
      expect(filterKindOf(field('x', type))).toBe('text')
    }
    expect(filterKindOf(field('x', 'gallery'))).toBe('media')
    expect(filterKindOf(field('x', 'json'))).toBeNull()
  })
})

describe('operators', () => {
  it('fit each kind of value', () => {
    expect(operatorsFor('text')).toEqual(['is', 'contains', 'empty', 'filled'])
    expect(operatorsFor('number')).toEqual(['is', 'gt', 'lt', 'between', 'empty'])
    expect(operatorsFor('boolean')).toEqual(['true', 'false'])
    expect(operatorsFor('select')).toEqual(['anyOf'])
    expect(operatorsFor('multiSelect')).toEqual(['includesAny'])
    expect(operatorsFor('date')).toEqual(['before', 'after', 'between', 'empty'])
    expect(operatorsFor('recordDate')).toEqual(['before', 'after', 'between'])
    expect(operatorsFor('relation')).toEqual(['is', 'empty'])
    expect(operatorsFor('relations')).toEqual(['includes', 'empty'])
    expect(operatorsFor('media')).toEqual(['has', 'hasNone'])
    expect(operatorsFor('status')).toEqual(['is'])
    expect(operatorsFor('sample')).toEqual(['yes', 'no'])
  })

  it('take none, one, two, or any number of values', () => {
    expect(valueCountOf('empty')).toBe('none')
    expect(valueCountOf('contains')).toBe('one')
    expect(valueCountOf('between')).toBe('two')
    expect(valueCountOf('anyOf')).toBe('many')
  })

  it('accept only values that fit', () => {
    const [, , , , , price, , state, , day, , author] = filterTargets(model)
    const complete = (target: typeof price, operator: RecordFilter['operator'], value: string) =>
      target ? isComplete({ key: target.key, operator, value }, target) : false

    expect(complete(price, 'between', '1,2')).toBe(true)
    expect(complete(price, 'between', '1')).toBe(false)
    expect(complete(price, 'gt', 'cheap')).toBe(false)
    expect(complete(price, 'contains', '1')).toBe(false)
    expect(complete(price, 'empty', '')).toBe(true)
    expect(complete(state, 'anyOf', 'open')).toBe(true)
    expect(complete(state, 'anyOf', 'open,closed')).toBe(false)
    expect(complete(day, 'before', '2026-02-30')).toBe(false)
    expect(complete(day, 'between', '2026-01-01,2026-01-31')).toBe(true)
    expect(complete(author, 'is', RECORD)).toBe(true)
    expect(complete(author, 'is', 'someone')).toBe(false)
  })
})

describe('page address', () => {
  it('reads the filters that fit the model, and leaves out the rest', () => {
    const query = {
      sort: '-price',
      'filter[status][is]': 'draft',
      'filter[price][between]': '10,20',
      'filter[cover][has]': '',
      'filter[featured][true]': null,
      'filter[body][contains]': 'x',
      'filter[missing][is]': 'x',
      'filter[heading][like]': 'x',
      'filter[day][before]': 'yesterday',
    }

    expect(filtersFrom(query, model)).toEqual([
      { key: 'status', operator: 'is', value: 'draft' },
      { key: 'price', operator: 'between', value: '10,20' },
      { key: 'cover', operator: 'has', value: '' },
      { key: 'featured', operator: 'true', value: '' },
    ])
  })

  it('writes the filters in place of the old ones, keeping the rest of the address', () => {
    const query = { sort: 'price', 'filter[heading][is]': 'Old' }
    const filters: RecordFilter[] = [
      { key: 'status', operator: 'is', value: 'published' },
      { key: 'heading', operator: 'contains', value: 'news, today' },
    ]
    const written = withFilters(query, filters)

    expect(written).toEqual({
      sort: 'price',
      'filter[status][is]': 'published',
      'filter[heading][contains]': 'news, today',
    })
    expect(filtersFrom(written as Record<string, string>, model)).toEqual(filters)
    expect(withFilters(written as Record<string, string>, [])).toEqual({ sort: 'price' })
  })

  it('keeps one filter per field, the last one added', () => {
    const first: RecordFilter = { key: 'price', operator: 'gt', value: '1' }
    const second: RecordFilter = { key: 'price', operator: 'lt', value: '9' }
    const status: RecordFilter = { key: 'status', operator: 'is', value: 'draft' }

    expect(addFilter(addFilter([first], status), second)).toEqual([second, status])
  })
})

describe('apiFilter', () => {
  const madrid = 'Europe/Madrid'
  const filters = (...items: [string, RecordFilter['operator'], string][]) =>
    apiFilter(
      items.map(([key, operator, value]) => ({ key, operator, value })),
      model,
      madrid,
    )

  it('asks records.list for each operator as the Content API names them', () => {
    expect(
      filters(
        ['status', 'is', 'changed'],
        ['heading', 'contains', 'news'],
        ['price', 'between', '10,20'],
        ['featured', 'false', ''],
        ['state', 'anyOf', 'open'],
        ['tags', 'includesAny', 'red'],
        ['related', 'includes', RECORD],
        ['cover', 'hasNone', ''],
      ),
    ).toEqual({
      status: { eq: 'changed' },
      heading: { contains: 'news' },
      price: { between: '10,20' },
      featured: { eq: 'false' },
      state: { in: 'open' },
      tags: { in: 'red' },
      related: { eq: RECORD },
      cover: { exists: 'false' },
    })
    expect(filters(['heading', 'empty', ''], ['author', 'is', RECORD])).toEqual({
      heading: { exists: 'false' },
      author: { eq: RECORD },
    })
  })

  it('compares calendar dates as days, and moments by the day they fall on in the time zone', () => {
    expect(filters(['day', 'before', '2026-01-31'])).toEqual({ day: { lt: '2026-01-31' } })
    expect(filters(['day', 'after', '2026-01-31'])).toEqual({ day: { gt: '2026-01-31' } })
    expect(filters(['day', 'between', '2026-01-01,2026-01-31'])).toEqual({
      day: { between: '2026-01-01,2026-01-31' },
    })
    expect(filters(['starts', 'before', '2026-01-31'])).toEqual({
      starts: { lt: '2026-01-30T23:00:00Z' },
    })
    expect(filters(['createdAt', 'after', '2026-07-31'])).toEqual({
      createdAt: { gt: '2026-07-31T21:59:59Z' },
    })
    expect(filters(['updatedAt', 'between', '2026-01-01,2026-01-31'])).toEqual({
      updatedAt: { between: '2025-12-31T23:00:00Z,2026-01-31T22:59:59Z' },
    })
  })

  it('leaves out filters that no longer fit the model', () => {
    expect(filters(['body', 'contains', 'x'], ['price', 'gt', 'cheap'])).toEqual({})
  })
})
