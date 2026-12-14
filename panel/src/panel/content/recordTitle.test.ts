import { describe, expect, it } from 'vitest'
import type { Field, Model } from '../schema/types'
import { recordTitle } from './recordTitle'
import type { EditorRecord } from './types'

const field = (apiKey: string, type: Field['type'], localized = false): Field => ({
  id: `f_${apiKey}`,
  apiKey,
  type,
  label: apiKey,
  required: false,
  localized,
  default: null,
  settings: {},
  validations: {},
  presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
})

const model: Model = {
  id: 'm_news',
  apiKey: 'news',
  kind: 'collection',
  label: 'News',
  description: '',
  publicRead: false,
  fields: [field('price', 'number'), field('title', 'text', true), field('slug', 'text')],
}

const record = (draft: Record<string, unknown>): EditorRecord => ({
  id: 'r1',
  model: 'news',
  status: 'draft',
  sample: false,
  locales: null,
  draft,
  published: null,
  publishedLocales: null,
  meta: { createdAt: '', updatedAt: '', publishedAt: null, firstPublishedAt: null, version: 1 },
})

describe('recordTitle', () => {
  it('uses the first text field, in the primary language', () => {
    expect(
      recordTitle(record({ title: { ca: 'Hola', en: 'Hello' }, slug: 'hola' }), model, 'ca'),
    ).toBe('Hola')
  })

  it('moves on to the next text field when the first is empty', () => {
    expect(recordTitle(record({ title: { en: 'Hello' }, slug: 'hola' }), model, 'ca')).toBe('hola')
  })

  it('is empty without any text', () => {
    expect(recordTitle(record({ price: 3 }), model, 'ca')).toBe('')
  })

  it('uses the title field of the model when it has one', () => {
    const named = { ...model, titleField: 'f_slug' }

    expect(recordTitle(record({ title: { ca: 'Hola' }, slug: 'hola' }), named, 'ca')).toBe('hola')
    expect(recordTitle(record({ title: { ca: 'Hola' } }), named, 'ca')).toBe('')
  })

  it('uses the record’s first language when it is not written in the primary one', () => {
    const english = { ...record({ title: { en: 'Hello' } }), locales: ['en', 'es'] }

    expect(recordTitle(english, model, 'ca')).toBe('Hello')
  })
})
