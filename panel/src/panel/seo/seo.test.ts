import { describe, expect, it } from 'vitest'
import type { Field, Model } from '../schema/types'
import {
  characters,
  defaultsFor,
  EMPTY_DEFAULTS,
  fallbackValues,
  hostOf,
  offersAppleTouchIcon,
  oneLine,
  pageTitle,
  seoPreview,
  shareableImage,
  withPart,
  type SeoDefaults,
} from './seo'
import type { Asset } from '../media/types'

const DEFAULTS: SeoDefaults = {
  ...EMPTY_DEFAULTS,
  locales: {
    ca: {
      siteName: 'Northwind',
      titleSuffix: ' · Northwind',
      title: 'Northwind, cafè',
      image: 'img-ca',
    },
    en: { titleSuffix: ' | Northwind', description: 'The neighbourhood café', siteName: '' },
  },
}

function field(apiKey: string, type: Field['type'], localized = false): Field {
  return {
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
  }
}

const MODEL = {
  id: 'm_news',
  apiKey: 'news',
  kind: 'collection',
  label: 'News',
  fields: [field('body', 'longText'), field('title', 'text', true), field('seo', 'seo', true)],
} as unknown as Model

describe('defaultsFor', () => {
  it('takes what a language leaves empty from the primary language', () => {
    expect(defaultsFor(DEFAULTS, 'en', 'ca')).toEqual({
      siteName: 'Northwind',
      titleSuffix: ' | Northwind',
      title: 'Northwind, cafè',
      description: 'The neighbourhood café',
      image: 'img-ca',
    })
    expect(defaultsFor(EMPTY_DEFAULTS, 'en', 'ca')).toEqual({})
  })
})

describe('seoPreview', () => {
  const ca = defaultsFor(DEFAULTS, 'ca', 'ca')

  it('takes the title from the field, then the record, with the suffix', () => {
    const base = { defaults: ca, siteNoIndex: false }

    expect(seoPreview({ ...base, value: { title: 'Hola' }, recordTitle: 'Notícia' }).title).toBe(
      'Hola · Northwind',
    )
    expect(seoPreview({ ...base, value: {}, recordTitle: 'Notícia' })).toMatchObject({
      title: 'Notícia · Northwind',
      shareTitle: 'Notícia',
    })
    expect(
      seoPreview({ ...base, value: { title: 'Hola · Northwind' }, recordTitle: null }).title,
    ).toBe('Hola · Northwind')
  })

  it('falls back to the default title or the site name without the suffix', () => {
    const base = { value: {}, recordTitle: null, siteNoIndex: false }

    expect(seoPreview({ ...base, defaults: ca }).title).toBe('Northwind, cafè')
    expect(seoPreview({ ...base, defaults: { siteName: 'Northwind' } }).title).toBe('Northwind')
    expect(seoPreview({ ...base, defaults: {} }).title).toBeNull()
  })

  it('takes description, image, and card from the field before the defaults, and the address from its canonical alone', () => {
    const base = {
      recordTitle: null,
      defaults: defaultsFor(DEFAULTS, 'en', 'ca'),
      siteNoIndex: false,
    }

    expect(seoPreview({ ...base, value: {} })).toMatchObject({
      description: 'The neighbourhood café',
      image: 'img-ca',
      url: null,
      twitterCard: 'summary_large_image',
    })
    expect(
      seoPreview({
        ...base,
        value: {
          description: 'Ours',
          image: 'img-own',
          canonical: 'https://example.org/a',
          twitterCard: 'summary',
        },
      }),
    ).toMatchObject({
      description: 'Ours',
      image: 'img-own',
      url: 'https://example.org/a',
      twitterCard: 'summary',
    })
    expect(seoPreview({ ...base, defaults: {}, value: {} }).twitterCard).toBe('summary')
  })

  it('keeps the page out of search results when the site or the field says so', () => {
    const base = { recordTitle: null, defaults: ca }

    expect(seoPreview({ ...base, value: {}, siteNoIndex: false }).noIndex).toBe(false)
    expect(seoPreview({ ...base, value: { noIndex: true }, siteNoIndex: false }).noIndex).toBe(true)
    expect(seoPreview({ ...base, value: {}, siteNoIndex: true }).noIndex).toBe(true)
  })
})

describe('pageTitle', () => {
  it('names the page after its first field that can be a title, in the language shown', () => {
    expect(pageTitle(MODEL, { title: { ca: 'Hola', en: ' Hello ' } }, 'en', 'ca')).toBe('Hello')
    expect(pageTitle(MODEL, { title: { ca: 'Hola' } }, 'en', 'ca')).toBe('Hola')
    expect(pageTitle(MODEL, { body: 'Text' }, 'en', 'ca')).toBeNull()
    expect(pageTitle({ ...MODEL, titleField: 'f_body' }, { body: 'Text' }, 'en', 'ca')).toBe('Text')
  })
})

describe('withPart', () => {
  it('changes one part, leaving empty parts and empty values out', () => {
    expect(withPart({ title: 'Hola' }, 'description', 'Text')).toEqual({
      title: 'Hola',
      description: 'Text',
    })
    expect(withPart({ title: 'Hola', noIndex: true }, 'noIndex', false)).toEqual({ title: 'Hola' })
    expect(withPart({ title: 'Hola' }, 'title', '')).toBeNull()
    expect(withPart(null, 'canonical', 'https://example.com')).toEqual({
      canonical: 'https://example.com',
    })
    // In the server's order, whatever order they are written in.
    expect(Object.keys(withPart({ description: 'Text' }, 'title', 'Hola') ?? {})).toEqual([
      'title',
      'description',
    ])
  })
})

describe('characters and hostOf', () => {
  it('counts characters as the server does and reads hosts', () => {
    expect(characters('cafè 👋')).toBe(6)
    expect(characters(undefined)).toBe(0)
    expect(hostOf('https://example.com/ca/a')).toBe('example.com')
    expect(hostOf('not a url')).toBeNull()
    expect(hostOf(null)).toBeNull()
  })
})

describe('SEO fallbacks', () => {
  const model = {
    ...MODEL,
    fields: [...MODEL.fields, field('photos', 'gallery')],
    seoFallbacks: { title: 'f_title', description: 'f_body', image: 'f_photos' },
  } as Model
  const image = (id: string, mime: string): Asset => ({ id, kind: 'image', mime }) as Asset

  it('reads the fallback fields in a language, on one line', () => {
    expect(
      fallbackValues(
        model,
        { title: { ca: 'Hola' }, body: 'Primera\n segona ', photos: ['a-svg', 'a-jpg'] },
        'en',
        'ca',
      ),
    ).toEqual({ title: 'Hola', description: 'Primera segona', images: ['a-svg', 'a-jpg'] })
    expect(fallbackValues(MODEL, {}, 'ca', 'ca')).toEqual({
      title: null,
      description: null,
      images: [],
    })
    expect(oneLine('  a\r\n  b ')).toBe('a b')
  })

  it('shares the first image that is not an SVG', () => {
    const assets = new Map([
      ['a-svg', image('a-svg', 'image/svg+xml')],
      ['a-jpg', image('a-jpg', 'image/jpeg')],
    ])

    expect(shareableImage(['a-svg', 'a-jpg'], assets)).toBe('a-jpg')
    expect(shareableImage(['a-svg', 'a-unread'], assets)).toBeNull()
  })

  it('puts the fallbacks after the field and before the record and the defaults', () => {
    const preview = seoPreview({
      value: { description: 'Own' },
      recordTitle: 'Record',
      defaults: defaultsFor(DEFAULTS, 'ca', 'ca'),
      siteNoIndex: false,
      fallback: { title: 'Fallback', description: 'Fallback text', image: 'a-jpg' },
    })

    expect(preview.title).toBe('Fallback · Northwind')
    expect(preview.description).toBe('Own')
    expect(preview.image).toBe('a-jpg')
  })
})

describe('offersAppleTouchIcon', () => {
  it('offers the iPhone icon for an SVG favicon, or when one is set', () => {
    expect(offersAppleTouchIcon('image/svg+xml', null)).toBe(true)
    expect(offersAppleTouchIcon('image/png', 'touch')).toBe(true)
    expect(offersAppleTouchIcon(null, 'touch')).toBe(true)
  })

  it('leaves it out for a PNG favicon, or none, without one set', () => {
    expect(offersAppleTouchIcon('image/png', null)).toBe(false)
    expect(offersAppleTouchIcon(null, null)).toBe(false)
  })
})
