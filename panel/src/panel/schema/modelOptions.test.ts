import { describe, expect, it } from 'vitest'
import {
  fallbacksOrNull,
  missingLocales,
  modelDialogTabOf,
  modelTabsWithErrors,
  orderOptions,
  orderValue,
  parseOrder,
  previewImageFields,
  seoFallbackFields,
  sortableFields,
} from './modelOptions'
import type { Field, FieldTypeName } from './types'

function field(apiKey: string, type: FieldTypeName, settings: Record<string, unknown> = {}): Field {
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

const MODEL = {
  fields: [
    field('title', 'text'),
    field('summary', 'longText', { format: 'plain' }),
    field('body', 'longText', { format: 'markdown' }),
    field('price', 'number'),
    field('place', 'location'),
    field('cover', 'media'),
    field('photos', 'gallery', { kinds: ['image', 'video'] }),
    field('files', 'gallery', { kinds: ['document'] }),
    field('author', 'relation'),
  ],
}

describe('model dialog tabs', () => {
  it('places each error in the tab of its input', () => {
    expect(modelDialogTabOf('label')).toBe('settings')
    expect(modelDialogTabOf('allLocalesRequired')).toBe('settings')
    expect(modelDialogTabOf('previewImageField')).toBe('presentation')
    expect(modelDialogTabOf('defaultOrder.by')).toBe('presentation')
    expect(modelDialogTabOf('seoFallbacks.image')).toBe('seo')
    expect(modelTabsWithErrors(['seoFallbacks.title', 'apiKey'])).toEqual(['settings', 'seo'])
  })
})

describe('fields the options may name', () => {
  it('sorts by fields whose values read in order', () => {
    expect(sortableFields(MODEL).map((item) => item.apiKey)).toEqual(['title', 'price'])
  })

  it('previews records with media fields that accept images', () => {
    expect(previewImageFields(MODEL).map((item) => item.apiKey)).toEqual(['cover', 'photos'])
  })

  it('falls back to one-line titles, plain descriptions, and images', () => {
    expect(seoFallbackFields(MODEL, 'title').map((item) => item.apiKey)).toEqual(['title'])
    expect(seoFallbackFields(MODEL, 'description').map((item) => item.apiKey)).toEqual([
      'title',
      'summary',
    ])
    expect(seoFallbackFields(MODEL, 'image').map((item) => item.apiKey)).toEqual([
      'cover',
      'photos',
    ])
  })

  it('leaves out fallbacks that name no field', () => {
    expect(fallbacksOrNull({ title: null, description: null, image: null })).toBeNull()
    expect(fallbacksOrNull({ title: 'f_title', description: null, image: null })).toEqual({
      title: 'f_title',
      description: null,
      image: null,
    })
  })
})

describe('default order', () => {
  it('offers the dates, the title, and each sortable field both ways', () => {
    expect(orderOptions(MODEL).map((option) => option.value)).toEqual([
      '',
      'manual',
      'updatedAt:desc',
      'updatedAt:asc',
      'title:asc',
      'title:desc',
      'f_title:asc',
      'f_title:desc',
      'f_price:asc',
      'f_price:desc',
    ])
  })

  it('reads and writes option values', () => {
    expect(orderValue(undefined)).toBe('')
    expect(orderValue({ by: 'f_price', direction: 'desc' })).toBe('f_price:desc')
    expect(parseOrder('f_price:desc')).toEqual({ by: 'f_price', direction: 'desc' })
    expect(parseOrder('')).toBeNull()
    expect(parseOrder('title:sideways')).toBeNull()
    // The manual order has no direction.
    expect(orderValue({ by: 'manual' })).toBe('manual')
    expect(parseOrder('manual')).toEqual({ by: 'manual' })
  })
})

describe('missingLocales', () => {
  it('lists the public languages a record lacks, only for models that need every language', () => {
    expect(missingLocales({ allLocalesRequired: true }, ['ca'], ['ca', 'en', 'fr'])).toEqual([
      'en',
      'fr',
    ])
    expect(missingLocales({ allLocalesRequired: true }, ['ca', 'en'], ['ca', 'en'])).toEqual([])
    expect(missingLocales({}, ['ca'], ['ca', 'en'])).toEqual([])
  })
})
