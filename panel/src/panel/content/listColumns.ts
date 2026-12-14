import { isLocation } from '../editors/values'
import { relationIds } from './relations'
import type { Field, FieldTypeName, ListColumns, Model, SelectOption } from '../schema/types'
import { displayLocale } from './recordLocales'
import type { EditorRecord } from './types'

/** Types short enough to read in a table cell. */
const LIST_TYPES: FieldTypeName[] = [
  'text',
  'slug',
  'number',
  'boolean',
  'select',
  'dateTime',
  'url',
  'email',
  'color',
  'location',
  'relation',
  'relations',
]

/** Whether a field links to other records, which a column shows by their titles. */
export function isRelationColumn(field: Field): boolean {
  return field.type === 'relation' || field.type === 'relations'
}

/**
 * What names the records a list links to: their titles by record ID as
 * `records.list` answers them (empty when untitled, null when the person
 * may not read them; a deleted record has none), and the words for those.
 */
export interface LinkNames {
  titles: Readonly<Record<string, string | null>>
  hidden: string
  untitled: string
}

/** What a record list shows in one cell, before formatting for the reader. */
export type Cell =
  | { kind: 'empty' }
  | { kind: 'text'; text: string }
  | { kind: 'number'; value: number }
  | { kind: 'boolean'; value: boolean }
  | { kind: 'option'; text: string }
  | { kind: 'date'; value: string; includeTime: boolean }
  | { kind: 'color'; value: string }
  | { kind: 'location'; latitude: number; longitude: number }
  | { kind: 'links'; titles: string[] }

/**
 * The field records are named after: the model's title field, or else its
 * first text field, as in `recordTitle`.
 */
export function titleField(model: Model): Field | undefined {
  return model.titleField
    ? model.fields.find((field) => field.id === model.titleField)
    : model.fields.find((field) => field.type === 'text')
}

/**
 * Whether a field can be a column of `model`'s list, as the server's
 * `ListColumns::fits`: any field of a form, whose submissions are read in
 * their list; in other models, a field whose values are short enough.
 */
export function canBeListColumn(field: Field, model: Pick<Model, 'kind'>): boolean {
  return model.kind === 'form' || LIST_TYPES.includes(field.type)
}

/**
 * The columns a person's record list of `model` uses: their own, chosen
 * from the list, or else the model's (undefined for the automatic ones).
 */
export function columnsFor(
  model: Model,
  personal: Readonly<Record<string, ListColumns>>,
): ListColumns | undefined {
  return personal[model.id] ?? model.listColumns
}

/**
 * The columns of a record list after the title: those chosen (by the
 * person or the model), in their order. Without a choice, a form shows
 * every field, since its list is where submissions are read; other models
 * show none, which keeps the list to the title and the built-in columns.
 * Fields that are gone or cannot be columns are skipped, and the title
 * field is never repeated as a column. A form's list has no title column
 * (a submission has no name of its own), so its title field is a column
 * like any other.
 */
export function listColumns(
  model: Model,
  columns: ListColumns | undefined = model.listColumns,
): Field[] {
  const title = model.kind === 'form' ? undefined : titleField(model)
  const ids =
    columns?.fields ?? (model.kind === 'form' ? model.fields.map((field) => field.id) : [])

  return ids.flatMap((id) => {
    const field = model.fields.find((candidate) => candidate.id === id)

    return field && field !== title && canBeListColumn(field, model) ? [field] : []
  })
}

/**
 * Which built-in columns the list shows: those the columns choose, or else
 * the status and when a record was last updated, since the languages are
 * shown only when chosen.
 */
export function builtInColumns(columns: ListColumns | undefined): Omit<ListColumns, 'fields'> {
  if (!columns) return { languages: false, status: true, updated: true }

  const { languages = true, status = true, updated = true } = columns

  return { languages, status, updated }
}

/** A field the columns chooser offers, and whether it is a column. */
export interface ColumnChoice {
  field: Field
  chosen: boolean
}

/**
 * What the columns chooser starts with: the current columns first, in their
 * order, then the other fields that can be columns, in the model's order.
 */
export function columnChoices(
  model: Model,
  columns: ListColumns | undefined = model.listColumns,
): ColumnChoice[] {
  const title = model.kind === 'form' ? undefined : titleField(model)
  const chosen = listColumns(model, columns)
  const others = model.fields.filter(
    (field) => field !== title && canBeListColumn(field, model) && !chosen.includes(field),
  )

  return [
    ...chosen.map((field) => ({ field, chosen: true })),
    ...others.map((field) => ({ field, chosen: false })),
  ]
}

/**
 * A field's value in a record, when translated in the language the record is
 * listed in (see `displayLocale`).
 */
function valueOf(field: Field, record: EditorRecord, primaryLocale: string): unknown {
  const value = record.draft[field.apiKey]

  if (!field.localized) return value

  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)[displayLocale(record.locales, primaryLocale)]
    : undefined
}

function isFilled(value: unknown): boolean {
  if (value === null || value === undefined) return false
  if (typeof value === 'string') return value.trim() !== ''
  if (Array.isArray(value)) return value.length > 0

  return true
}

/**
 * The titles a relation cell shows, in link order: records that no longer
 * exist are left out, and those the person may not read are named as such.
 */
function linkTitles(value: unknown, names: LinkNames): string[] {
  return relationIds(value).flatMap((id) => {
    const title = names.titles[id]

    if (title === undefined) return []

    return [title === null ? names.hidden : title.trim() || names.untitled]
  })
}

/**
 * How a relation cell reads: the first title, and "+N" for the others
 * ("Émilie du Châtelet +2"), with every title for the tooltip.
 */
export function summarizeLinks(titles: readonly string[]): { text: string; full: string } {
  const [first = '', ...others] = titles

  return {
    text: others.length > 0 ? `${first} +${others.length}` : first,
    full: titles.join(', '),
  }
}

/** The cell of `field` for `record`; `names` name what relation fields link to. */
export function cellOf(
  field: Field,
  record: EditorRecord,
  primaryLocale: string,
  names: LinkNames = { titles: {}, hidden: '', untitled: '' },
): Cell {
  const value = valueOf(field, record, primaryLocale)

  if (!isFilled(value)) return { kind: 'empty' }

  switch (field.type) {
    case 'relation':
    case 'relations': {
      const titles = linkTitles(value, names)

      return titles.length > 0 ? { kind: 'links', titles } : { kind: 'empty' }
    }
    case 'number':
      return typeof value === 'number' ? { kind: 'number', value } : { kind: 'empty' }
    case 'boolean':
      return { kind: 'boolean', value: value === true }
    case 'select': {
      const options = Array.isArray(field.settings.options)
        ? (field.settings.options as SelectOption[])
        : []

      return {
        kind: 'option',
        text: options.find((o) => o.value === value)?.label ?? String(value),
      }
    }
    case 'dateTime':
      return {
        kind: 'date',
        value: String(value),
        includeTime: field.settings.includeTime !== false,
      }
    case 'color':
      return { kind: 'color', value: String(value) }
    case 'location':
      return isLocation(value)
        ? { kind: 'location', latitude: value.latitude, longitude: value.longitude }
        : { kind: 'empty' }
    default:
      return { kind: 'text', text: String(value) }
  }
}

/**
 * The languages of a record that are filled, for lists of translated models:
 * among `locales` (the record's languages), those with a title when the
 * title is translated, otherwise those where any translated field has a
 * value.
 */
export function filledLocales(record: EditorRecord, model: Model, locales: string[]): string[] {
  const title = titleField(model)
  const fields = title?.localized ? [title] : model.fields.filter((field) => field.localized)

  return locales.filter((code) =>
    fields.some((field) => {
      const value = record.draft[field.apiKey]

      return (
        typeof value === 'object' &&
        value !== null &&
        !Array.isArray(value) &&
        isFilled((value as Record<string, unknown>)[code])
      )
    }),
  )
}
