import { fieldKinds } from '../media/assets'
import type { DefaultOrder, Field, FieldTypeName, Model, SeoFallbacks } from './types'

/** The tabs of the model settings dialog, in order. */
export const MODEL_DIALOG_TABS = ['settings', 'presentation', 'seo'] as const

export type ModelDialogTab = (typeof MODEL_DIALOG_TABS)[number]

/** The tab of the model dialog holding the input of an API error key, such as `defaultOrder.by`. */
export function modelDialogTabOf(key: string): ModelDialogTab {
  const root = key.split('.')[0]

  if (root === 'previewImageField' || root === 'defaultOrder') return 'presentation'
  if (root === 'seoFallbacks') return 'seo'

  return 'settings'
}

/** The tabs holding an error, in dialog order. */
export function modelTabsWithErrors(keys: readonly string[]): ModelDialogTab[] {
  const failing = new Set(keys.map(modelDialogTabOf))

  return MODEL_DIALOG_TABS.filter((tab) => failing.has(tab))
}

/** Types whose values sort in an order people read, as the server's `DefaultOrder::sortable`. */
const SORTABLE_TYPES: FieldTypeName[] = [
  'text',
  'slug',
  'number',
  'boolean',
  'select',
  'dateTime',
  'url',
  'email',
  'color',
]

/** The fields a model's records can be put in order by. */
export function sortableFields(model: Pick<Model, 'fields'>): Field[] {
  return model.fields.filter((field) => SORTABLE_TYPES.includes(field.type))
}

/** Media and gallery fields that accept images: what a model's preview image can be. */
export function previewImageFields(model: Pick<Model, 'fields'>): Field[] {
  return model.fields.filter(
    (field) =>
      (field.type === 'media' || field.type === 'gallery') && fieldKinds(field).includes('image'),
  )
}

/** One choice of default order, as the model dialog lists it. */
export interface OrderOption {
  /** `by:direction`, `manual`, or `''` for the default. */
  value: string
  /** What it sorts by: `manual`, `updatedAt`, `title`, or a field. */
  by: string
  direction: 'asc' | 'desc' | null
  field?: Field
}

/**
 * The orders a model's records can be listed in: none (the panel lists
 * the last changed first, sites get the newest first), the order editors
 * drag them into, by last change either way, by title A–Z or Z–A, and by
 * each sortable field ascending and descending.
 */
export function orderOptions(model: Pick<Model, 'fields'>): OrderOption[] {
  return [
    { value: '', by: 'updatedAt', direction: null },
    { value: 'manual', by: 'manual', direction: null },
    { value: 'updatedAt:desc', by: 'updatedAt', direction: 'desc' },
    { value: 'updatedAt:asc', by: 'updatedAt', direction: 'asc' },
    { value: 'title:asc', by: 'title', direction: 'asc' },
    { value: 'title:desc', by: 'title', direction: 'desc' },
    ...sortableFields(model).flatMap((field) =>
      (['asc', 'desc'] as const).map((direction) => ({
        value: `${field.id}:${direction}`,
        by: field.id,
        direction,
        field,
      })),
    ),
  ]
}

/** The option value of an order; none is `''`. */
export function orderValue(order: DefaultOrder | undefined): string {
  if (!order) return ''

  return order.by === 'manual' ? 'manual' : `${order.by}:${order.direction ?? 'asc'}`
}

/** The order an option value stands for; null for the default. */
export function parseOrder(value: string): DefaultOrder | null {
  if (value === 'manual') return { by: 'manual' }

  const [by, direction] = value.split(':')

  return by && (direction === 'asc' || direction === 'desc') ? { by, direction } : null
}

/** The fields that can stand in for each part of an empty SEO field, as the server's `SeoFallbacks::fits`. */
export function seoFallbackFields(model: Pick<Model, 'fields'>, part: keyof SeoFallbacks): Field[] {
  return model.fields.filter((field) => {
    switch (part) {
      case 'title':
        return field.type === 'text'
      case 'description':
        return (
          field.type === 'text' ||
          (field.type === 'longText' && (field.settings.format ?? 'plain') === 'plain')
        )
      case 'image':
        return (
          (field.type === 'media' || field.type === 'gallery') &&
          fieldKinds(field).includes('image')
        )
    }
  })
}

/** Fallbacks as the server takes them: null when none names a field. */
export function fallbacksOrNull(fallbacks: SeoFallbacks): SeoFallbacks | null {
  return fallbacks.title || fallbacks.description || fallbacks.image ? fallbacks : null
}

/**
 * The public languages a record of a model that needs every language is
 * not written in, in project order; none for other models.
 */
export function missingLocales(
  model: Pick<Model, 'allLocalesRequired'>,
  recordCodes: readonly string[],
  publicCodes: readonly string[],
): string[] {
  return model.allLocalesRequired === true
    ? publicCodes.filter((code) => !recordCodes.includes(code))
    : []
}
