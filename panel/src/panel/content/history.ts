import type { BlockValue, Field, Model } from '../schema/types'
import { SEO_PARTS, type SeoValue } from '../seo/seo'
import { blockSummary, isBlock } from './blocks'
import { relationIds } from './relations'
import type { RecordEditor } from './types'

/** What a revision records, as `records.revisions` names it. */
export type RevisionAction = 'created' | 'saved' | 'published' | 'unpublished' | 'imported'

/** What made a revision: an edit, a restore, a package, initial data, or a schedule. */
export type RevisionOrigin = 'edit' | 'restore' | 'import' | 'seed' | 'schedule'

/** A revision in a record's history, as `records.revisions` lists it. */
export interface RevisionSummary {
  id: string
  action: RevisionAction
  origin: RevisionOrigin
  status: 'draft' | 'published' | 'changed'
  /** The draft's languages then; null when the record followed every language. */
  locales: string[] | null
  /** Null once the person or token no longer exists. */
  actor: RecordEditor | null
  createdAt: string
}

/** One revision with the values it kept, as `records.revision` answers it. */
export interface RevisionDetail extends RevisionSummary {
  recordId: string
  values: Record<string, unknown>
}

/**
 * One step inside a field's value: a block of a blocks field (`index` is
 * its place in the version that has it, `change` whether it was added or
 * removed), a field of that block, or a part of an SEO value.
 */
export type RevisionPlace =
  | { kind: 'block'; index: number; model: Model | undefined; change: BlockChange }
  | { kind: 'field'; field: Field }
  | { kind: 'part'; name: keyof SeoValue }

/** Whether a block is new in the draft, gone from it, or in both. */
export type BlockChange = 'added' | 'removed' | 'changed'

/** One value compared between a revision and the current draft. */
export interface RevisionRow {
  /** Unique among the rows: the field's API name, its language, and the places inside it. */
  key: string
  field: Field
  locale: string | null
  /** Where the value sits inside the field's; empty for the whole value. */
  place: RevisionPlace[]
  revision: unknown
  current: unknown
  changed: boolean
}

/** Finds a block model by its ID, to name the blocks a value holds. */
export type BlockModels = (id: string) => Model | undefined

/** The words a value's summary uses, in the person's language. */
export interface ValueWords {
  yes: string
  no: string
  items: (count: number) => string
}

/** How long a value's summary gets before it is cut. */
const MAX_TEXT = 160

/** JSON with object keys sorted, so values that only differ in key order compare equal. */
function canonical(value: unknown): string {
  if (Array.isArray(value)) return `[${value.map(canonical).join(',')}]`

  if (value !== null && typeof value === 'object') {
    const entries = Object.entries(value as Record<string, unknown>)
      .filter(([, item]) => item !== undefined)
      .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))

    return `{${entries.map(([key, item]) => `${JSON.stringify(key)}:${canonical(item)}`).join(',')}}`
  }

  return JSON.stringify(value ?? null)
}

/** Whether a value is empty as the server stores it: null, an empty text, list, or object. */
export function isEmptyValue(value: unknown): boolean {
  return (
    value === null ||
    value === undefined ||
    value === '' ||
    (Array.isArray(value) && value.length === 0) ||
    (typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length === 0)
  )
}

/** Whether two values are the same value, empty ones alike. */
export function sameValue(a: unknown, b: unknown): boolean {
  if (isEmptyValue(a) && isEmptyValue(b)) return true

  return canonical(a) === canonical(b)
}

function byLocale(value: unknown): Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {}
}

function blockList(value: unknown): BlockValue[] | null {
  if (isEmptyValue(value)) return []

  return Array.isArray(value) && value.every(isBlock) ? value : null
}

function seoValue(value: unknown): Record<string, unknown> | null {
  if (isEmptyValue(value)) return {}

  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null
}

interface RowBase {
  key: string
  field: Field
  locale: string | null
  place: RevisionPlace[]
}

/**
 * The rows of one value: a single row when it is unchanged or cannot be
 * split, and otherwise a row for each block added, removed, or changed in
 * a blocks field (matched by ID, so moving a block changes nothing it
 * holds), down to the fields that changed inside them (the block as a
 * whole when none of its model's fields did), and a row for each part of
 * an SEO value that changed. Blocks only moved, with nothing
 * changed inside, leave the value as one row.
 */
function valueRows(
  base: RowBase,
  before: unknown,
  after: unknown,
  blocks: BlockModels,
): RevisionRow[] {
  const whole: RevisionRow = {
    ...base,
    revision: before,
    current: after,
    changed: !sameValue(before, after),
  }

  if (!whole.changed) return [whole]

  const rows =
    base.field.type === 'blocks'
      ? blockRows(base, before, after, blocks)
      : base.field.type === 'seo'
        ? seoRows(base, before, after)
        : []

  return rows.length > 0 ? rows : [whole]
}

function blockRows(
  base: RowBase,
  before: unknown,
  after: unknown,
  blocks: BlockModels,
): RevisionRow[] {
  const old = blockList(before)
  const now = blockList(after)

  if (old === null || now === null) return []

  const row = (block: BlockValue, index: number, change: BlockChange = 'changed'): RowBase => ({
    ...base,
    key: `${base.key}.${block.id}`,
    place: [...base.place, { kind: 'block', index, model: blocks(block.type), change }],
  })

  const changed = now.flatMap((block, index): RevisionRow[] => {
    const earlier = old.find((item) => item.id === block.id)

    if (!earlier) {
      return [{ ...row(block, index, 'added'), revision: null, current: block, changed: true }]
    }
    if (sameValue(earlier, block)) return []

    const model = blocks(block.type)

    if (!model || earlier.type !== block.type) {
      return [{ ...row(block, index), revision: earlier, current: block, changed: true }]
    }

    const inner = row(block, index)
    const fields = model.fields.flatMap((field) =>
      valueRows(
        {
          ...inner,
          key: `${inner.key}.${field.apiKey}`,
          place: [...inner.place, { kind: 'field', field }],
        },
        earlier.values[field.apiKey] ?? null,
        block.values[field.apiKey] ?? null,
        blocks,
      ).filter((item) => item.changed),
    )

    return fields.length > 0
      ? fields
      : [{ ...inner, revision: earlier, current: block, changed: true }]
  })

  const removed = old.flatMap((block, index): RevisionRow[] =>
    now.some((item) => item.id === block.id)
      ? []
      : [{ ...row(block, index, 'removed'), revision: block, current: null, changed: true }],
  )

  return [...changed, ...removed]
}

function seoRows(base: RowBase, before: unknown, after: unknown): RevisionRow[] {
  const old = seoValue(before)
  const now = seoValue(after)

  if (old === null || now === null) return []

  return SEO_PARTS.filter((name) => !sameValue(old[name], now[name])).map((name) => ({
    ...base,
    key: `${base.key}.${name}`,
    place: [...base.place, { kind: 'part', name }],
    revision: old[name] ?? null,
    current: now[name] ?? null,
    changed: true,
  }))
}

/**
 * Every value of a model compared between a revision and the current
 * draft, in field order: a shared field once, a translated one in each of
 * `locales` (the project's, in its order) that either version has. A
 * changed blocks or SEO value is split into the blocks and parts that
 * changed (see `valueRows`), with `blocks` naming the block models.
 */
export function compareRevision(
  model: Model,
  revision: Readonly<Record<string, unknown>>,
  current: Readonly<Record<string, unknown>>,
  locales: readonly string[],
  blocks: BlockModels,
): RevisionRow[] {
  return model.fields.flatMap((field): RevisionRow[] => {
    if (!field.localized) {
      return valueRows(
        { key: field.apiKey, field, locale: null, place: [] },
        revision[field.apiKey] ?? null,
        current[field.apiKey] ?? null,
        blocks,
      )
    }

    const before = byLocale(revision[field.apiKey])
    const after = byLocale(current[field.apiKey])

    return locales
      .filter((locale) => locale in before || locale in after)
      .flatMap((locale) =>
        valueRows(
          { key: `${field.apiKey}.${locale}`, field, locale, place: [] },
          before[locale] ?? null,
          after[locale] ?? null,
          blocks,
        ),
      )
  })
}

/** The field or SEO part a row's value belongs to, as its last place names it. */
function rowTarget(row: RevisionRow): Field | keyof SeoValue {
  const last = row.place.at(-1)

  if (last?.kind === 'part') return last.name

  return last?.kind === 'field' ? last.field : row.field
}

/**
 * The asset IDs a row compares, when its value is one or several files of
 * the media library (a media or gallery field, or an SEO sharing image),
 * so the comparison can name them; empty for any other value.
 */
export function rowAssetIds(row: RevisionRow): string[] {
  const target = rowTarget(row)
  const holdsAssets =
    target === 'image' || (typeof target === 'object' && ['media', 'gallery'].includes(target.type))

  return holdsAssets ? [...relationIds(row.revision), ...relationIds(row.current)] : []
}

/**
 * A value of files as their names (`names` by asset ID, the ID itself for
 * one not read yet), joined and cut like any other value.
 */
export function filesText(value: unknown, names: ReadonlyMap<string, string>): string {
  return cut(
    relationIds(value)
      .map((id) => names.get(id) ?? id)
      .join(', '),
  )
}

/** Whether a row compares the X card of an SEO value. */
export function isCardRow(row: RevisionRow): boolean {
  return rowTarget(row) === 'twitterCard'
}

function cut(text: string): string {
  const flat = text.replace(/\s+/g, ' ').trim()

  return flat.length > MAX_TEXT ? `${flat.slice(0, MAX_TEXT - 1)}…` : flat
}

/**
 * A value in a few words, to read side by side: text without its markup,
 * numbers, yes or no, lists of short values joined, a block as its
 * editor sums it up (`blockSummary`, with `blocks` naming its model), and
 * longer structures as how many items they hold. Empty values are an
 * empty text.
 */
export function valueText(value: unknown, words: ValueWords, blocks?: BlockModels): string {
  if (isEmptyValue(value)) return ''
  if (typeof value === 'string') return cut(value.replace(/<[^>]*>/g, ' '))
  if (typeof value === 'number') return String(value)
  if (typeof value === 'boolean') return value ? words.yes : words.no

  if (isBlock(value)) {
    return (
      blockSummary(value, blocks?.(value.type)) || words.items(Object.keys(value.values).length)
    )
  }

  if (Array.isArray(value)) {
    return value.every((item) => ['string', 'number', 'boolean'].includes(typeof item))
      ? cut(value.map((item) => valueText(item, words)).join(', '))
      : words.items(value.length)
  }

  return cut(JSON.stringify(value))
}

/**
 * The fields that errors are keyed by (`apiKey`, `apiKey.locale`, with a
 * place inside blocks after it), named by their labels, a translated one
 * with its language code; keys of no field (`locales.en`) stay as they are.
 */
export function fieldNames(model: Model, keys: readonly string[]): string[] {
  const names = keys.map((key) => {
    const [apiKey = '', second] = key.split('.')
    const field = model.fields.find((item) => item.apiKey === apiKey)

    if (!field) return key

    return field.localized && second ? `${field.label} (${second})` : field.label
  })

  return [...new Set(names)]
}

/**
 * The i18n key naming what a revision did: its action, or, for a draft
 * saved from another revision, that it was restored.
 */
export function revisionLabelKey(revision: Pick<RevisionSummary, 'action' | 'origin'>): string {
  return revision.origin === 'restore'
    ? 'panel.records.history.actions.restored'
    : `panel.records.history.actions.${revision.action}`
}
