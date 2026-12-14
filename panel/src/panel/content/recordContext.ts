import type { InjectionKey } from 'vue'
import type { Field, Model } from '../schema/types'

/**
 * The record a form edits, which its fields read at any depth inside
 * blocks: the actions packages add beside them (`registries.fieldActions`)
 * are given it, and a media field shows its assets' texts in the language
 * open. `RecordForm` provides it; each is read when used, so it follows the
 * form.
 */
export interface RecordContext {
  model: () => Model
  /** Null while the record is new. */
  recordId: () => string | null
  /** The language open. */
  locale: () => string
  /** The record's languages; for a new record, those it starts with. */
  locales: () => readonly string[]
  /** As the form holds them, unsaved changes included. */
  values: () => Readonly<Record<string, unknown>>
}

export const recordContextKey: InjectionKey<RecordContext> = Symbol('recordContext')

/**
 * `values` with `field`'s value set: in `locale` for a translated field,
 * keeping its other languages; the one value of a shared field otherwise.
 */
export function withFieldValue(
  values: Readonly<Record<string, unknown>>,
  field: Pick<Field, 'apiKey' | 'localized'>,
  locale: string,
  value: unknown,
): Record<string, unknown> {
  if (!field.localized) return { ...values, [field.apiKey]: value }

  const current = values[field.apiKey]
  const translations =
    typeof current === 'object' && current !== null && !Array.isArray(current) ? current : {}

  return { ...values, [field.apiKey]: { ...translations, [locale]: value } }
}
