import { describe, expect, it } from 'vitest'
import type { Field, Model } from '../schema/types'
import {
  builtInColumns,
  cellOf,
  columnChoices,
  columnsFor,
  filledLocales,
  listColumns,
  summarizeLinks,
  titleField,
} from './listColumns'
import type { EditorRecord } from './types'

const field = (
  apiKey: string,
  type: Field['type'],
  localized = false,
  settings: Record<string, unknown> = {},
): Field => ({
  id: `f_${apiKey}`,
  apiKey,
  type,
  label: apiKey,
  required: false,
  localized,
  default: null,
  settings,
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
    field('title', 'text', true),
    field('body', 'longText', true),
    field('author', 'relation'),
    field('stage', 'select', false, {
      options: [
        { value: 'idea', label: 'Idea' },
        { value: 'ready', label: 'Ready' },
      ],
    }),
    field('featured', 'boolean'),
    field('publishedAt', 'dateTime', false, { includeTime: false }),
    field('readingTime', 'number'),
  ],
}

const record = (draft: Record<string, unknown>): EditorRecord => ({
  id: 'r1',
  model: 'articles',
  status: 'draft',
  sample: false,
  locales: null,
  draft,
  published: null,
  publishedLocales: null,
  meta: {
    createdAt: '2026-11-14T10:00:00Z',
    updatedAt: '2026-11-14T10:00:00Z',
    publishedAt: null,
    firstPublishedAt: null,
    version: 1,
  },
})

describe('listColumns', () => {
  it('shows only the title, the status, and the update time until columns are chosen', () => {
    expect(titleField(model)?.apiKey).toBe('title')
    expect(listColumns(model)).toEqual([])
    expect(builtInColumns(model.listColumns)).toEqual({
      languages: false,
      status: true,
      updated: true,
    })
  })

  it('leaves out the title field the model names', () => {
    const named: Model = {
      ...model,
      titleField: 'f_publishedAt',
      listColumns: {
        fields: ['f_publishedAt', 'f_title'],
        languages: true,
        status: true,
        updated: true,
      },
    }

    expect(titleField(named)?.apiKey).toBe('publishedAt')
    expect(listColumns(named).map((column) => column.apiKey)).toEqual(['title'])
  })

  it('follows the columns the model chooses, in their order', () => {
    const chosen: Model = {
      ...model,
      listColumns: {
        fields: ['f_readingTime', 'f_title', 'f_body', 'f_missing', 'f_stage'],
        languages: false,
        status: true,
        updated: false,
      },
    }

    // The title is never a column again, and long or unknown fields are skipped.
    expect(listColumns(chosen).map((column) => column.apiKey)).toEqual(['readingTime', 'stage'])
    expect(builtInColumns(chosen.listColumns)).toEqual({
      languages: false,
      status: true,
      updated: false,
    })
  })

  it('offers the chosen columns first, then the other short fields', () => {
    const chosen: Model = {
      ...model,
      listColumns: { fields: ['f_readingTime'], languages: true, status: true, updated: true },
    }

    expect(columnChoices(chosen).map((choice) => [choice.field.apiKey, choice.chosen])).toEqual([
      ['readingTime', true],
      ['author', false],
      ['stage', false],
      ['featured', false],
      ['publishedAt', false],
    ])
  })
})

describe('personal columns', () => {
  const modelColumns = { fields: ['f_stage'], languages: true, status: true, updated: true }
  const chosen: Model = { ...model, listColumns: modelColumns }
  const mine = {
    fields: ['f_featured', 'f_gone', 'f_readingTime'],
    languages: true,
    status: false,
    updated: true,
  }

  it('uses the person’s own columns over the model’s', () => {
    const columns = columnsFor(chosen, { m_articles: mine, m_other: modelColumns })

    expect(columns).toBe(mine)
    expect(listColumns(chosen, columns).map((column) => column.apiKey)).toEqual([
      'featured',
      'readingTime',
    ])
    expect(builtInColumns(columns)).toEqual({ languages: true, status: false, updated: true })
  })

  it('falls back to the model’s columns, then the automatic ones', () => {
    expect(columnsFor(chosen, { m_other: mine })).toBe(modelColumns)
    expect(columnsFor(model, {})).toBeUndefined()
    expect(listColumns(model, columnsFor(model, {}))).toEqual([])
  })

  it('offers the person’s columns first in the chooser', () => {
    expect(
      columnChoices(chosen, mine).map((choice) => [choice.field.apiKey, choice.chosen]),
    ).toEqual([
      ['featured', true],
      ['readingTime', true],
      ['author', false],
      ['stage', false],
      ['publishedAt', false],
    ])
  })
})

describe('cellOf', () => {
  const values = record({
    title: { en: 'Hello', ca: '' },
    stage: 'ready',
    featured: false,
    publishedAt: '2026-11-14',
    readingTime: 4,
  })
  const cell = (apiKey: string) => {
    const target = model.fields.find((item) => item.apiKey === apiKey)

    if (!target) throw new Error(apiKey)

    return cellOf(target, values, 'en')
  }

  it('reads each type for display', () => {
    expect(cell('title')).toEqual({ kind: 'text', text: 'Hello' })
    expect(cell('stage')).toEqual({ kind: 'option', text: 'Ready' })
    expect(cell('featured')).toEqual({ kind: 'boolean', value: false })
    expect(cell('publishedAt')).toEqual({
      kind: 'date',
      value: '2026-11-14',
      includeTime: false,
    })
    expect(cell('readingTime')).toEqual({ kind: 'number', value: 4 })
  })

  it('reads slugs, colours, and locations', () => {
    const extra = record({
      slug: 'hello',
      color: '#ff8800',
      place: { latitude: 41.39, longitude: 2.17 },
    })

    expect(cellOf(field('slug', 'slug'), extra, 'en')).toEqual({ kind: 'text', text: 'hello' })
    expect(cellOf(field('color', 'color'), extra, 'en')).toEqual({
      kind: 'color',
      value: '#ff8800',
    })
    expect(cellOf(field('place', 'location'), extra, 'en')).toEqual({
      kind: 'location',
      latitude: 41.39,
      longitude: 2.17,
    })
    expect(
      listColumns(
        { ...model, fields: [field('data', 'json'), field('slug', 'slug')] },
        { fields: ['f_data', 'f_slug'], languages: true, status: true, updated: true },
      ).map((column) => column.apiKey),
    ).toEqual(['slug'])
  })

  it('is empty without a value', () => {
    expect(cell('author')).toEqual({ kind: 'empty' })
    expect(cellOf(field('title', 'text', true), values, 'ca')).toEqual({ kind: 'empty' })
  })
})

describe('relation cells', () => {
  const people = field('people', 'relations')
  const names = {
    titles: { a: 'Émilie du Châtelet', b: 'Grace Hopper', c: 'Ada Lovelace', d: null, e: '  ' },
    hidden: 'Hidden record',
    untitled: 'Untitled',
  }
  const linking = (value: unknown, target = people) =>
    cellOf(target, record({ people: value, author: value }), 'en', names)

  it('names the linked records by their titles', () => {
    expect(linking(['a'])).toEqual({ kind: 'links', titles: ['Émilie du Châtelet'] })
    expect(cellOf(field('author', 'relation'), record({ author: 'b' }), 'en', names)).toEqual({
      kind: 'links',
      titles: ['Grace Hopper'],
    })
    expect(linking(['a', 'b', 'c'])).toEqual({
      kind: 'links',
      titles: ['Émilie du Châtelet', 'Grace Hopper', 'Ada Lovelace'],
    })
  })

  it('names records the person cannot read or that have no title, and skips deleted ones', () => {
    expect(linking(['d', 'e'])).toEqual({ kind: 'links', titles: ['Hidden record', 'Untitled'] })
    expect(linking(['gone', 'a'])).toEqual({ kind: 'links', titles: ['Émilie du Châtelet'] })
    expect(linking(['gone'])).toEqual({ kind: 'empty' })
    expect(linking([])).toEqual({ kind: 'empty' })
  })

  it('shows the first title and how many more, with every title for the tooltip', () => {
    expect(summarizeLinks(['Émilie du Châtelet'])).toEqual({
      text: 'Émilie du Châtelet',
      full: 'Émilie du Châtelet',
    })
    expect(summarizeLinks(['Émilie du Châtelet', 'Grace Hopper', 'Ada Lovelace'])).toEqual({
      text: 'Émilie du Châtelet +2',
      full: 'Émilie du Châtelet, Grace Hopper, Ada Lovelace',
    })
  })

  it('lets relations be columns', () => {
    const chosen = {
      fields: ['f_author', 'f_people'],
      languages: true,
      status: true,
      updated: true,
    }

    expect(
      listColumns({ ...model, fields: [...model.fields, people] }, chosen).map((c) => c.apiKey),
    ).toEqual(['author', 'people'])
  })
})

describe('filledLocales', () => {
  it('lists the languages with a title', () => {
    expect(
      filledLocales(record({ title: { en: 'Hello', ca: ' ', es: 'Hola' } }), model, [
        'en',
        'ca',
        'es',
      ]),
    ).toEqual(['en', 'es'])
  })

  it('looks at every translated field when the title is not translated', () => {
    const shared: Model = {
      ...model,
      fields: [field('name', 'text'), field('summary', 'longText', true)],
    }

    expect(
      filledLocales(record({ name: 'A', summary: { ca: 'Resum' } }), shared, ['en', 'ca']),
    ).toEqual(['ca'])
  })
})

describe('form lists', () => {
  const form: Model = {
    ...model,
    id: 'm_contact',
    apiKey: 'contact',
    kind: 'form',
    label: 'Contact',
    fields: [
      field('name', 'text'),
      field('message', 'longText'),
      field('topics', 'select', false, { multiple: true }),
      field('cv', 'file'),
    ],
  }

  const shown = { languages: true, status: true, updated: true }

  it('shows every field, the title field included, until columns are chosen, long ones included', () => {
    expect(listColumns(form).map((column) => column.apiKey)).toEqual([
      'name',
      'message',
      'topics',
      'cv',
    ])
    expect(
      listColumns(form, { ...shown, fields: ['f_cv', 'f_name'] }).map((c) => c.apiKey),
    ).toEqual(['cv', 'name'])
    expect(
      columnChoices(form, { ...shown, fields: ['f_cv'] }).map((c) => [c.field.apiKey, c.chosen]),
    ).toEqual([
      ['cv', true],
      ['name', false],
      ['message', false],
      ['topics', false],
    ])
  })

  it('keeps other models to short fields', () => {
    expect(
      listColumns(model, { ...shown, fields: ['f_body', 'f_readingTime'] }).map((c) => c.apiKey),
    ).toEqual(['readingTime'])
  })
})
