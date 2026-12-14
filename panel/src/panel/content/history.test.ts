import { describe, expect, it } from 'vitest'
import type { Field, Model } from '../schema/types'
import {
  compareRevision,
  fieldNames,
  filesText,
  isCardRow,
  isEmptyValue,
  revisionLabelKey,
  rowAssetIds,
  sameValue,
  valueText,
  type ValueWords,
} from './history'

const field = (apiKey: string, localized = false, type = 'text'): Field =>
  ({ id: apiKey, apiKey, type, label: apiKey, localized }) as Field
const model = { fields: [field('title', true), field('price'), field('tags')] } as Model
const hero = {
  id: 'm_hero',
  label: 'Hero',
  fields: [field('heading'), field('lead'), field('items', false, 'blocks')],
} as Model
const blockModels = (id: string): Model | undefined => (id === hero.id ? hero : undefined)
const block = (id: string, values: Record<string, unknown>, type = hero.id) => ({
  id,
  type,
  values,
})
const words: ValueWords = { yes: 'Yes', no: 'No', items: (count) => `${count} items` }

describe('history', () => {
  it('compares each shared value, and each language of a translated one', () => {
    const rows = compareRevision(
      model,
      { title: { ca: 'Hola', en: 'Hello' }, price: 5, tags: ['a', 'b'] },
      { title: { ca: 'Hola', es: 'Hola' }, price: 6, tags: ['a', 'b'] },
      ['ca', 'en', 'es'],
      blockModels,
    )

    expect(rows.map((row) => [row.key, row.changed])).toEqual([
      ['title.ca', false],
      ['title.en', true],
      ['title.es', true],
      ['price', true],
      ['tags', false],
    ])
    expect(rows[1]).toMatchObject({ locale: 'en', revision: 'Hello', current: null, place: [] })
  })

  it('splits changed blocks into the fields that changed, and names added and removed ones', () => {
    const page = { fields: [field('sections', true, 'blocks')] } as Model
    const rows = compareRevision(
      page,
      {
        sections: {
          en: [
            block('a', { heading: 'Welcome', lead: 'Same' }),
            block('b', { heading: 'Gone' }),
            block('c', { heading: 'Kept' }),
          ],
        },
      },
      {
        sections: {
          en: [
            block('c', { heading: 'Kept' }),
            block('a', { heading: 'Hello', lead: 'Same' }),
            block('d', { heading: 'New' }),
          ],
        },
      },
      ['en'],
      blockModels,
    )

    expect(
      rows.map((row) => [
        row.key,
        row.place.map((place) =>
          place.kind === 'block'
            ? `${place.index}:${place.model?.label ?? '?'}:${place.change}`
            : place.kind === 'field'
              ? place.field.apiKey
              : place.name,
        ),
        row.revision === null ? null : valueText(row.revision, words, blockModels),
        row.current === null ? null : valueText(row.current, words, blockModels),
      ]),
    ).toEqual([
      ['sections.en.a.heading', ['1:Hero:changed', 'heading'], 'Welcome', 'Hello'],
      ['sections.en.d', ['2:Hero:added'], null, 'New'],
      ['sections.en.b', ['1:Hero:removed'], 'Gone', null],
    ])
  })

  it('keeps blocks only moved, blocks of unknown models, and unchanged values as one row', () => {
    const page = { fields: [field('sections', false, 'blocks')] } as Model
    const moved = compareRevision(
      page,
      { sections: [block('a', { heading: 'A' }), block('b', { heading: 'B' })] },
      { sections: [block('b', { heading: 'B' }), block('a', { heading: 'A' })] },
      [],
      blockModels,
    )
    const unknown = compareRevision(
      page,
      { sections: [block('a', { x: 1 }, 'm_other')] },
      { sections: [block('a', { x: 2 }, 'm_other')] },
      [],
      blockModels,
    )

    expect(moved).toMatchObject([{ key: 'sections', place: [], changed: true }])
    expect(unknown).toMatchObject([
      {
        key: 'sections.a',
        place: [{ kind: 'block', index: 0, model: undefined, change: 'changed' }],
      },
    ])
  })

  it('follows nested blocks, and keeps a block whose change no field holds as one row', () => {
    const page = { fields: [field('sections', false, 'blocks')] } as Model
    const rows = compareRevision(
      page,
      {
        sections: [
          block('a', { items: [block('n', { heading: 'Inner' })] }),
          block('b', { heading: 'B', removedField: 1 }),
        ],
      },
      {
        sections: [
          block('a', { items: [block('n', { heading: 'Inside' })] }),
          block('b', { heading: 'B', removedField: 2 }),
        ],
      },
      [],
      blockModels,
    )

    expect(rows.map((row) => row.key)).toEqual(['sections.a.items.n.heading', 'sections.b'])
    expect(rows[0]).toMatchObject({ revision: 'Inner', current: 'Inside' })
  })

  it('splits a changed SEO value into the parts that changed', () => {
    const page = { fields: [field('seo', true, 'seo')] } as Model
    const rows = compareRevision(
      page,
      { seo: { en: { title: 'Old', canonical: 'https://example.com/' } } },
      { seo: { en: { title: 'Old', description: 'New text' } } },
      ['en'],
      blockModels,
    )

    expect(rows.map((row) => [row.key, row.revision, row.current])).toEqual([
      ['seo.en.description', null, 'New text'],
      ['seo.en.canonical', 'https://example.com/', null],
    ])
  })

  it('treats empty values alike and ignores the order of keys', () => {
    expect(sameValue(null, '')).toBe(true)
    expect(sameValue([], undefined)).toBe(true)
    expect(sameValue({ a: 1, b: [1, 2] }, { b: [1, 2], a: 1 })).toBe(true)
    expect(sameValue([1, 2], [2, 1])).toBe(false)
    expect(isEmptyValue({})).toBe(true)
    expect(isEmptyValue(0)).toBe(false)
  })

  it('sums a value up in a few words', () => {
    expect(valueText('<p>Hello <b>world</b></p>', words)).toBe('Hello world')
    expect(valueText(true, words)).toBe('Yes')
    expect(valueText(3.5, words)).toBe('3.5')
    expect(valueText(['red', 'blue'], words)).toBe('red, blue')
    expect(valueText([{ type: 'quote' }, { type: 'image' }], words)).toBe('2 items')
    expect(
      valueText(block('a', { size: 2, lead: 'Second', heading: '<b>Hi</b>' }), words, blockModels),
    ).toBe('Hi')
    expect(valueText(block('a', { size: 2 }), words, blockModels)).toBe('1 items')
    expect(valueText({ latitude: 1, longitude: 2 }, words)).toBe('{"latitude":1,"longitude":2}')
    expect(valueText(null, words)).toBe('')
    expect(valueText('x'.repeat(200), words)).toHaveLength(160)
  })

  it('finds the files a row compares, and the X card rows', () => {
    const page = {
      fields: [
        field('cover', false, 'media'),
        field('photos', false, 'gallery'),
        field('seo', false, 'seo'),
      ],
    } as Model
    const rows = compareRevision(
      page,
      { cover: 'a1', photos: ['a2'], seo: { image: 'a4', title: 'Old', twitterCard: 'summary' } },
      { cover: null, photos: ['a2', 'a3'], seo: { image: 'a5', title: 'New' } },
      [],
      blockModels,
    )

    expect(rows.map(rowAssetIds)).toEqual([['a1'], ['a2', 'a2', 'a3'], [], ['a4', 'a5'], []])
    expect(rows.map(isCardRow)).toEqual([false, false, false, false, true])
    expect(filesText(['a2', 'a3'], new Map([['a2', 'Harbour.png']]))).toBe('Harbour.png, a3')
    expect(filesText(null, new Map())).toBe('')
  })

  it('finds the files of a media field inside a changed block', () => {
    const gallery = { ...hero, fields: [field('heading'), field('photo', false, 'media')] }
    const rows = compareRevision(
      { fields: [field('sections', false, 'blocks')] } as Model,
      { sections: [block('a', { heading: 'A', photo: 'a1' })] },
      { sections: [block('a', { heading: 'A', photo: 'a2' })] },
      [],
      (id) => (id === hero.id ? gallery : undefined),
    )

    expect(rows.map((row) => [row.key, rowAssetIds(row)])).toEqual([
      ['sections.a.photo', ['a1', 'a2']],
    ])
  })

  it('names the fields errors are keyed by', () => {
    expect(fieldNames(model, ['title.en', 'title.ca', 'price', 'locales.es'])).toEqual([
      'title (en)',
      'title (ca)',
      'price',
      'locales.es',
    ])
  })

  it('names restored drafts apart from other saves', () => {
    expect(revisionLabelKey({ action: 'saved', origin: 'restore' })).toBe(
      'panel.records.history.actions.restored',
    )
    expect(revisionLabelKey({ action: 'published', origin: 'schedule' })).toBe(
      'panel.records.history.actions.published',
    )
  })
})
