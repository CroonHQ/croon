import { utcToZonedInput, zonedInputToUtc } from '../../shared/dates'
import type { RecordEditor } from './types'

/** A planned publication or unpublication, as `records.get` answers it. */
export interface ScheduleEntry {
  action: 'publish' | 'unpublish'
  /** ISO 8601, UTC. */
  at: string
  /** Who planned it; null once they no longer exist. */
  by: RecordEditor | null
  failedAt: string | null
  failure: { reason: string; errors?: Record<string, string> } | null
}

/** A record's schedule: each action, or null when none is planned. */
export interface RecordSchedule {
  publish: ScheduleEntry | null
  unpublish: ScheduleEntry | null
}

/** When the records of a list are due to change, as `records.list` answers it by record ID. */
export interface ListedSchedule {
  publishAt: string | null
  unpublishAt: string | null
  failed: boolean
}

export const NO_SCHEDULE: RecordSchedule = { publish: null, unpublish: null }

/**
 * What `records.schedule` takes from the schedule form, whose times are
 * wall-clock times in `timeZone` (`datetime-local` values): a time for
 * each action that changed, null for one cleared, and nothing for one left
 * as it was. Null when a time cannot be read.
 */
export function scheduleInput(
  form: { publishAt: string; unpublishAt: string },
  current: RecordSchedule,
  timeZone: string,
): { publishAt?: string | null; unpublishAt?: string | null } | null {
  const input: { publishAt?: string | null; unpublishAt?: string | null } = {}

  for (const key of ['publishAt', 'unpublishAt'] as const) {
    const entry = key === 'publishAt' ? current.publish : current.unpublish
    const typed = form[key].trim()
    const before = entry ? utcToZonedInput(entry.at, timeZone) : ''

    // A failed schedule is planned again even at the same time.
    if (typed === before && !entry?.failedAt) continue

    if (typed === '') {
      if (entry) input[key] = null

      continue
    }

    const utc = zonedInputToUtc(typed, timeZone)

    if (utc === null) return null

    input[key] = utc
  }

  return input
}

/** The schedule form's values: each planned time as the person's wall-clock time. */
export function scheduleForm(
  schedule: RecordSchedule,
  timeZone: string,
): { publishAt: string; unpublishAt: string } {
  return {
    publishAt: schedule.publish ? utcToZonedInput(schedule.publish.at, timeZone) : '',
    unpublishAt: schedule.unpublish ? utcToZonedInput(schedule.unpublish.at, timeZone) : '',
  }
}

/** The failed entries of a schedule, publication first. */
export function failedEntries(schedule: RecordSchedule): ScheduleEntry[] {
  return [schedule.publish, schedule.unpublish].filter(
    (entry): entry is ScheduleEntry => entry !== null && entry.failedAt !== null,
  )
}
