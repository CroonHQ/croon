import type { Field } from '../schema/types'

/**
 * Values of a record form as plain data that no later edit can change, to
 * compare the form with later.
 */
export function snapshot(values: Readonly<Record<string, unknown>>): Record<string, unknown> {
  return JSON.parse(JSON.stringify(values)) as Record<string, unknown>
}

/**
 * The values of a record form that differ from those last loaded or saved,
 * keyed as the admin API keys errors: `apiName` for a shared field and
 * `apiName.locale` for a language of a translated one, so the language and
 * field tabs and groups holding them can say so. A value of empty text, an
 * empty list, or a missing language counts as no value, as the server
 * stores it, so a field typed in and emptied again has no unsaved change.
 */
export function changedKeys(
  fields: readonly Pick<Field, 'apiKey' | 'localized'>[],
  saved: Readonly<Record<string, unknown>>,
  current: Readonly<Record<string, unknown>>,
): string[] {
  return fields.flatMap((field) => {
    if (!field.localized) {
      return sameValue(saved[field.apiKey], current[field.apiKey]) ? [] : [field.apiKey]
    }

    const before = translations(saved[field.apiKey])
    const after = translations(current[field.apiKey])
    const locales = [...new Set([...Object.keys(before), ...Object.keys(after)])]

    return locales
      .filter((locale) => !sameValue(before[locale], after[locale]))
      .map((locale) => `${field.apiKey}.${locale}`)
  })
}

/**
 * Whether a key of `changedKeys`, or of an error, is a value in `locale`:
 * its second part names the language of a translated field (`title.en`,
 * or `sections.en.0.title` inside the blocks of one).
 */
export function isKeyInLocale(key: string, locale: string): boolean {
  return key.split('.')[1] === locale
}

function translations(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {}
}

function sameValue(a: unknown, b: unknown): boolean {
  return canonical(a) === canonical(b)
}

/**
 * A value as comparable text. Only the value as a whole counts as empty
 * (empty text or an empty list is no value, as the server stores it); what
 * is inside a value, such as JSON, is compared exactly, key order included.
 */
function canonical(value: unknown): string {
  const empty = value === undefined || value === '' || (Array.isArray(value) && value.length === 0)

  return JSON.stringify(empty ? null : value) ?? 'null'
}
