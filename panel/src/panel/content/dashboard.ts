import { zonedParts } from '../../shared/dates'
import type { ModelKind } from '../schema/types'
import type { EditorRecord, ListedRecord } from './types'

/** Records of a model by status, as `dashboard.get` counts them. */
export interface RecordCounts {
  total: number
  draft: number
  published: number
  changed: number
}

/** One collection or singleton in the overview: see https://croon.dev/docs/admin-api. */
export interface ModelSummary {
  id: string
  apiKey: string
  label: string
  kind: ModelKind
  records: RecordCounts
  /** A singleton's record and its status; null for collections and empty singletons. */
  record: { id: string; status: EditorRecord['status'] } | null
}

/**
 * A recently edited record without its values, its title, and who edited
 * it while they still exist: a person, or an API token (named only to
 * those who manage tokens).
 */
export interface RecentEdit extends ListedRecord {
  updatedBy: { type: 'user' | 'token'; name: string | null } | null
}

/** Records created and published in the week starting `start` (a Monday, UTC). */
export interface WeekCount {
  start: string
  created: number
  published: number
}

export interface Dashboard {
  models: ModelSummary[]
  recent: RecentEdit[]
  weeks: WeekCount[]
  /** The version of a loaded Pro, or null without it. */
  pro: string | null
}

/** The share of a model's records in each status, in whole percent, for a stacked bar. */
export function statusShares(
  counts: RecordCounts,
): Record<'published' | 'changed' | 'draft', number> {
  if (counts.total === 0) return { published: 0, changed: 0, draft: 0 }

  const share = (count: number): number => (count / counts.total) * 100

  return {
    published: share(counts.published),
    changed: share(counts.changed),
    draft: share(counts.draft),
  }
}

/** The greeting for the hour it is in the person's time zone: morning from 5:00, afternoon from 12:00, evening from 18:00. */
export function partOfDay(now: Date, timeZone: string): 'morning' | 'afternoon' | 'evening' {
  const { hour } = zonedParts(now, timeZone)

  if (hour >= 5 && hour < 12) return 'morning'
  if (hour >= 12 && hour < 18) return 'afternoon'

  return 'evening'
}

/** The first word of a person's name, to greet them by. */
export function firstName(name: string): string {
  return name.trim().split(/\s+/)[0] ?? ''
}

/** Collections the dashboard offers a New record button for. */
export const QUICK_CREATE = 3

/**
 * The collections to offer a new record in: those with the most records,
 * which are the ones written most often, in schema order on a tie.
 * Singletons have their one record and are left out.
 */
export function quickCreate(models: readonly ModelSummary[]): ModelSummary[] {
  return models
    .filter((model) => model.kind === 'collection')
    .map((model, index) => ({ model, index }))
    .sort((a, b) => b.model.records.total - a.model.records.total || a.index - b.index)
    .slice(0, QUICK_CREATE)
    .map(({ model }) => model)
}
