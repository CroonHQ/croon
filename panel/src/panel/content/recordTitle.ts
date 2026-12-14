import type { Model } from '../schema/types'
import { displayLocale } from './recordLocales'
import type { EditorRecord } from './types'

/**
 * What to call a record in lists and pickers, in the primary language for
 * translated fields (or the record's first language when it is not written
 * in the primary one): the model's title field when it has one, otherwise
 * its first text field with a value; empty when there is none.
 */
export function recordTitle(record: EditorRecord, model: Model, primaryLocale: string): string {
  const locale = displayLocale(record.locales, primaryLocale)
  const candidates = model.titleField
    ? model.fields.filter((field) => field.id === model.titleField)
    : model.fields.filter((field) => field.type === 'text')

  for (const field of candidates) {
    const value = record.draft[field.apiKey]
    const text =
      field.localized && typeof value === 'object' && value !== null
        ? (value as Record<string, unknown>)[locale]
        : value

    if (typeof text === 'string' && text.trim() !== '') return text
  }

  return ''
}
