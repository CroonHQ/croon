import { describe, expect, it } from 'vitest'
import type { Field, Locale, Model } from '../schema/types'
import {
  includableFields,
  queryParameters,
  servesImages,
  sortableFields,
  startingQueries,
  type ContentQuery,
} from './contentQuery'
import { queryString } from './examples'

function field(apiKey: string, type: Field['type'], settings: Field['settings'] = {}): Field {
  return {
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
  }
}

function model(extra: Partial<Model> = {}): Model {
  return {
    id: 'm_news',
    apiKey: 'news',
    kind: 'collection',
    label: 'News',
    description: '',
    publicRead: false,
    fields: [
      field('body', 'longText'),
      field('title', 'text'),
      field('state', 'select', {
        options: [
          { value: 'done', label: 'Done' },
          { value: 'next', label: 'Next' },
        ],
      }),
      field('price', 'number'),
      field('happensAt', 'dateTime', { includeTime: true }),
      field('author', 'relation', { models: ['m_author'] }),
      field('sections', 'blocks', { models: ['m_quote'] }),
      field('slug', 'slug'),
    ],
    ...extra,
  }
}

const locales: Locale[] = [
  { code: 'ca', name: 'Català', status: 'public' },
  { code: 'es', name: 'Español', status: 'hidden' },
  { code: 'en', name: 'English', status: 'public' },
]

const plain: ContentQuery = {
  locale: '',
  fields: [],
  filters: [],
  sort: '',
  descending: false,
  limit: 10,
  include: [],
  placeholders: false,
}

/** The parameters of `plain` with `changes`, one `name=value` each. */
function asked(changes: Partial<ContentQuery>, of: Model = model(), timeZone = 'UTC'): string[] {
  return queryParameters({ ...plain, ...changes }, of, locales, timeZone).map(
    ([name, value]) => `${name}=${value}`,
  )
}

/** What each starting query of a model asks for. */
function starts(of: Model, languages: Locale[] = locales): string[][] {
  return startingQueries(of, languages).map(({ kind, query }) => [
    kind,
    decodeURIComponent(queryString(queryParameters(query, of, languages, 'UTC'))),
  ])
}

describe('startingQueries', () => {
  it('lists, filters, sorts in another public language, and finds by slug', () => {
    expect(starts(model())).toEqual([
      ['list', 'limit=10'],
      ['filter', 'filter[state]=done&limit=10'],
      ['sort', 'sort=title&limit=10&locale=en'],
      ['slug', 'filter[slug]=hello-world&limit=1'],
    ])
  })

  it('filters by a boolean without a select', () => {
    const of = model({ fields: [field('title', 'text'), field('featured', 'boolean')] })

    expect(starts(of)[1]).toEqual(['filter', 'filter[featured]=true&limit=10'])
  })

  it('leaves out what the model cannot do, and sorts by the newest without a title', () => {
    expect(starts(model({ fields: [field('body', 'longText')] }))).toEqual([
      ['list', 'limit=10'],
      ['sort', 'sort=-publishedAt&limit=10&locale=en'],
    ])
  })

  it('never asks for a hidden language, nor for the primary one', () => {
    expect(starts(model(), locales.slice(0, 2))[2]).toEqual(['sort', 'sort=title&limit=10'])
  })

  it('sorts by the title field when it can sort', () => {
    const of = model({
      titleField: 'f_name',
      fields: [field('heading', 'text'), field('name', 'email')],
    })

    expect(startingQueries(of, locales)[1]?.field?.apiKey).toBe('name')
  })

  it('gives a singleton its record only, and blocks nothing', () => {
    expect(starts(model({ kind: 'singleton' }))).toEqual([['list', '']])
    expect(starts(model({ kind: 'block' }))).toEqual([])
  })
})

describe('queryParameters', () => {
  it('writes each filter as the Content API takes it', () => {
    expect(
      asked({
        filters: [
          { key: 'title', operator: 'contains', value: 'fair' },
          { key: 'state', operator: 'anyOf', value: 'done,next' },
          { key: 'price', operator: 'between', value: '10,20' },
          { key: 'slug', operator: 'filled', value: '' },
        ],
      }),
    ).toEqual([
      'filter[title][contains]=fair',
      'filter[state][in]=done,next',
      'filter[price][between]=10,20',
      'filter[slug][exists]=true',
      'limit=10',
    ])
  })

  it('reads the days of a filter in the time zone given', () => {
    const filters = [{ key: 'happensAt', operator: 'before', value: '2027-01-10' } as const]

    expect(asked({ filters }, model(), 'Europe/Madrid')[0]).toBe(
      'filter[happensAt][lt]=2027-01-09T23:00:00Z',
    )
  })

  it('names fields and relations in the order of the model', () => {
    expect(
      asked({
        fields: ['author', 'title'],
        include: ['author'],
        sort: 'price',
        descending: true,
        limit: 5,
        locale: 'en',
        placeholders: true,
      }),
    ).toEqual([
      'sort=-price',
      'limit=5',
      'locale=en',
      'fields=title,author',
      'include=author',
      'placeholders=true',
    ])
  })

  it('includes no relation of a field it does not return', () => {
    expect(asked({ fields: ['title'], include: ['author'] })).toEqual(['limit=10', 'fields=title'])
  })

  it('leaves out what the model no longer has, and a language now hidden', () => {
    expect(
      asked({
        fields: ['gone'],
        include: ['gone'],
        sort: 'gone',
        filters: [{ key: 'gone', operator: 'is', value: 'x' }],
        locale: 'es',
      }),
    ).toEqual(['limit=10'])
  })

  it('sends a singleton nothing that only a list takes', () => {
    const home = model({ kind: 'singleton' })

    expect(asked({ sort: 'title', include: ['author'] }, home)).toEqual(['include=author'])
  })

  it('sorts by the manual order only in a model that has one', () => {
    const manual = model({ defaultOrder: { by: 'manual' } })

    expect(asked({ sort: 'position' }, manual)).toEqual(['sort=position', 'limit=10'])
    expect(asked({ sort: 'position' })).toEqual(['limit=10'])
  })
})

describe('what a model offers', () => {
  it('sorts by single values, and by the date when a field is named like one', () => {
    const of = model({
      fields: [
        field('title', 'text'),
        field('createdAt', 'dateTime'),
        field('tags', 'multiSelect'),
        field('author', 'relation', { models: ['m_author'] }),
      ],
    })

    expect(sortableFields(of).map((item) => item.apiKey)).toEqual(['title'])
  })

  it('includes relations and blocks, never one that points at no model', () => {
    const of = model({ fields: [...model().fields, field('empty', 'relations', { models: [] })] })

    expect(includableFields(of).map((item) => item.apiKey)).toEqual(['author', 'sections'])
  })

  it('offers placeholders to models that can serve images', () => {
    expect(servesImages(model({ fields: [field('cover', 'media')] }))).toBe(true)
    expect(servesImages(model({ fields: [field('title', 'text')] }))).toBe(false)
  })
})
