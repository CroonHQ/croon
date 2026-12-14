import type { InjectionKey } from 'vue'
import type { Asset } from '../media/types'
import { fieldType } from '../schema/fieldTypes'
import type { Model } from '../schema/types'

/** The value of an SEO field in one language: see `SeoValue` on the server. */
export interface SeoValue {
  title?: string
  description?: string
  /** An image asset's ID. */
  image?: string
  noIndex?: true
  canonical?: string
  twitterCard?: TwitterCard
}

export type TwitterCard = 'summary' | 'summary_large_image'

export const TWITTER_CARDS: TwitterCard[] = ['summary', 'summary_large_image']

/** The parts of a value in the order the server stores them, so an edit back to it is no change. */
export const SEO_PARTS: (keyof SeoValue)[] = [
  'title',
  'description',
  'image',
  'noIndex',
  'canonical',
  'twitterCard',
]

/** The project's SEO defaults in one language. */
export interface SeoLocaleDefaults {
  siteName?: string
  titleSuffix?: string
  title?: string
  description?: string
  image?: string
}

/** The project's SEO defaults, as `seo.defaults.get` answers them. */
export interface SeoDefaults {
  locales: Record<string, SeoLocaleDefaults>
  favicon: string | null
  /** The iPhone icon, a PNG asset; optional, for a favicon that is an SVG. */
  appleTouchIcon: string | null
  siteUrl: string | null
  /** Null decides by the environment: indexed in production only. */
  noIndex: boolean | null
  twitter: string | null
  facebookAppId: string | null
  profiles: string[]
}

export const EMPTY_DEFAULTS: SeoDefaults = {
  locales: {},
  favicon: null,
  appleTouchIcon: null,
  siteUrl: null,
  noIndex: null,
  twitter: null,
  facebookAppId: null,
  profiles: [],
}

/** Lengths search engines show, past which the editor warns; the field may set others. */
export const DEFAULT_TITLE_LIMIT = 70
export const DEFAULT_DESCRIPTION_LIMIT = 160

/** Media types a sharing image cannot be: social networks do not show SVG, and the server refuses it. */
export const SHARING_IMAGE_REFUSED: readonly string[] = ['image/svg+xml']

/**
 * Whether the settings offer the iPhone icon: when the favicon is an SVG,
 * which an iPhone cannot use, or when one is already set. With a PNG
 * favicon, sites take the iPhone icon from it.
 */
export function offersAppleTouchIcon(
  faviconMime: string | null,
  appleTouchIcon: string | null,
): boolean {
  return appleTouchIcon !== null || faviconMime === 'image/svg+xml'
}

/** The record an SEO field belongs to, which its preview names. */
export interface SeoPage {
  model: () => Model
  values: () => Readonly<Record<string, unknown>>
  locale: () => string
  primaryLocale: () => string
}

export const seoPageKey: InjectionKey<SeoPage> = Symbol('seoPage')

/**
 * The defaults of one language, each part left empty there taken from the
 * primary language's, as the server reads them.
 */
export function defaultsFor(
  defaults: SeoDefaults,
  locale: string,
  primaryLocale: string,
): SeoLocaleDefaults {
  return { ...defaults.locales[primaryLocale], ...withoutEmpty(defaults.locales[locale] ?? {}) }
}

/** A field's value with the part `key` changed; empty parts are left out, and a value without any is null. */
export function withPart<K extends keyof SeoValue>(
  value: unknown,
  key: K,
  part: SeoValue[K] | '' | false | null,
): SeoValue | null {
  const empty = part === '' || part === false || part === null || part === undefined
  const parts: Partial<Record<keyof SeoValue, unknown>> = { ...readSeoValue(value), [key]: part }
  const next = Object.fromEntries(
    SEO_PARTS.filter((name) => parts[name] !== undefined && (name !== key || !empty)).map(
      (name) => [name, parts[name]],
    ),
  ) as SeoValue

  return Object.keys(next).length === 0 ? null : next
}

/** A stored value as the editor reads it: anything else is an empty value. */
export function readSeoValue(value: unknown): SeoValue {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as SeoValue)
    : {}
}

/** How many characters a text has, as the server counts them (code points). */
export function characters(text: string | undefined): number {
  return [...(text ?? '')].length
}

/** A record's title in a language, as the server names its pages: the title field, else the first field with a value that can be a title. */
export function pageTitle(
  model: Model,
  values: Readonly<Record<string, unknown>>,
  locale: string,
  primaryLocale: string,
): string | null {
  const candidates = model.titleField
    ? model.fields.filter((field) => field.id === model.titleField)
    : model.fields.filter((field) => fieldType(field.type).canBeTitle)

  for (const field of candidates) {
    const text = valueIn(values[field.apiKey], field.localized, locale, primaryLocale)

    if (typeof text === 'string' && text.trim() !== '') return text.trim()
  }

  return null
}

/** A value in a language, falling back to the primary language for a translated field. */
export function valueIn(
  value: unknown,
  localized: boolean,
  locale: string,
  primaryLocale: string,
): unknown {
  if (!localized) return value ?? null

  const translations =
    typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : {}

  return translations[locale] ?? translations[primaryLocale] ?? null
}

/**
 * What a model's SEO fallback fields say of a record in a language, as
 * the server reads them: the title and description on one line, and the
 * asset IDs of the image field, of which the first that can be shared is
 * used (see `shareableImage`).
 */
export interface SeoFallbackValues {
  title: string | null
  description: string | null
  images: string[]
}

/** The values of a record's SEO fallback fields in a language, falling back as values do. */
export function fallbackValues(
  model: Model,
  values: Readonly<Record<string, unknown>>,
  locale: string,
  primaryLocale: string,
): SeoFallbackValues {
  const read = (id: string | null | undefined): unknown => {
    const field = id ? model.fields.find((item) => item.id === id) : undefined

    return field ? valueIn(values[field.apiKey], field.localized, locale, primaryLocale) : null
  }
  const text = (id: string | null | undefined): string | null => {
    const value = read(id)
    const line = typeof value === 'string' ? oneLine(value) : ''

    return line === '' ? null : line
  }
  const images = read(model.seoFallbacks?.image)

  return {
    title: text(model.seoFallbacks?.title),
    description: text(model.seoFallbacks?.description),
    images: (Array.isArray(images) ? images : [images]).filter(
      (id): id is string => typeof id === 'string',
    ),
  }
}

/**
 * The first of `ids` that sharing cards can show: an image read in
 * `assets` that is not of a type social networks refuse (SVG). Assets not
 * read yet are skipped.
 */
export function shareableImage(
  ids: readonly string[],
  assets: ReadonlyMap<string, Asset | null>,
): string | null {
  return (
    ids.find((id) => {
      const asset = assets.get(id)

      return asset?.kind === 'image' && !SHARING_IMAGE_REFUSED.includes(asset.mime)
    }) ?? null
  )
}

/** Text on one line, as the server keeps SEO texts: line breaks become spaces, trimmed. */
export function oneLine(text: string): string {
  return text.replace(/\s*(?:\r\n|\r|\n)\s*/g, ' ').trim()
}

/** What a page shows in search results and sharing cards: see `SeoPresenter` on the server. */
export interface SeoPreview {
  /** The page title, with the suffix when it comes from the page. */
  title: string | null
  /** The title sharing cards show, without the suffix. */
  shareTitle: string | null
  description: string | null
  /** The image asset's ID. */
  image: string | null
  url: string | null
  siteName: string | null
  noIndex: boolean
  twitterCard: TwitterCard
}

/**
 * The preview of a page, with the same precedence as the Content API's
 * `meta`: the field's value, then the model's fallback fields (`fallback`,
 * its image already one that can be shared), then the record's title or
 * the project's defaults.
 */
export function seoPreview(options: {
  value: SeoValue
  recordTitle: string | null
  defaults: SeoLocaleDefaults
  siteNoIndex: boolean
  fallback?: { title: string | null; description: string | null; image: string | null }
}): SeoPreview {
  const { value, defaults, fallback } = options
  const base = value.title?.trim() || fallback?.title || options.recordTitle
  const suffix = defaults.titleSuffix ?? ''
  const title = base
    ? base.endsWith(suffix)
      ? base
      : base + suffix
    : (defaults.title ?? defaults.siteName ?? null)
  const image = value.image ?? fallback?.image ?? defaults.image ?? null

  return {
    title,
    shareTitle: base || title,
    description: value.description?.trim() || fallback?.description || defaults.description || null,
    image,
    url: value.canonical || null,
    siteName: defaults.siteName ?? null,
    noIndex: options.siteNoIndex || value.noIndex === true,
    twitterCard: value.twitterCard ?? (image ? 'summary_large_image' : 'summary'),
  }
}

/** The host of an address, as search results and cards show it; null for none. */
export function hostOf(url: string | null): string | null {
  if (!url) return null

  try {
    return new URL(url).host
  } catch {
    return null
  }
}

function withoutEmpty(defaults: SeoLocaleDefaults): SeoLocaleDefaults {
  return Object.fromEntries(
    Object.entries(defaults).filter(([, part]) => typeof part === 'string' && part !== ''),
  )
}
