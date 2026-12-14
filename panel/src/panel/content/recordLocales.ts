import type { Field, Model } from '../schema/types'
import type { EditorRecord } from './types'

/**
 * The languages a record is written in, in project order: its own list, or
 * every language of the project when it follows them all (`locales: null`).
 */
export function localesOf(record: Pick<EditorRecord, 'locales'>, projectCodes: string[]): string[] {
  return record.locales ?? projectCodes
}

/** The languages a new record of `model` starts with, as the server gives them. */
export function newRecordLocales(
  model: Pick<Model, 'newRecordLocales'>,
  projectCodes: string[],
): string[] {
  return model.newRecordLocales === 'primary' ? projectCodes.slice(0, 1) : projectCodes
}

/** The project's languages a record is not written in, which it can add, in project order. */
export function addableLocales(recordCodes: readonly string[], projectCodes: string[]): string[] {
  return projectCodes.filter((code) => !recordCodes.includes(code))
}

/**
 * Why the server refused to add a language to a record, as the Add a
 * language dialog explains it: a copied value of a unique field that
 * another record already holds in the new language, a language the record
 * already has, or a language the project or the record no longer has.
 */
export type AddLocaleProblem =
  { kind: 'notUnique'; field: Field; locale: string } | { kind: 'duplicate' } | { kind: 'unknown' }

/**
 * The problem behind the errors of a refused `records.addLocale`, or
 * undefined for errors it does not explain. Errors are keyed as the admin
 * API keys them: `locale`, `copyFrom`, or `apiName.locale`.
 */
export function addLocaleProblem(
  errors: Readonly<Record<string, string>>,
  fields: readonly Field[],
): AddLocaleProblem | undefined {
  if (errors.locale === 'duplicate') return { kind: 'duplicate' }
  if (errors.locale === 'unknown_locale' || errors.copyFrom === 'unknown_locale') {
    return { kind: 'unknown' }
  }

  for (const [key, code] of Object.entries(errors)) {
    const [apiKey, locale] = key.split('.')
    const field = fields.find((candidate) => candidate.apiKey === apiKey)

    if (code === 'not_unique' && field && locale) return { kind: 'notUnique', field, locale }
  }

  return undefined
}

/**
 * The language a record is named and listed in: the primary one when the
 * record is written in it, otherwise the record's first language.
 */
export function displayLocale(locales: readonly string[] | null, primaryLocale: string): string {
  return !locales || locales.includes(primaryLocale) ? primaryLocale : (locales[0] ?? primaryLocale)
}
