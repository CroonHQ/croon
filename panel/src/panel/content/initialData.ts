import { ApiError, operation } from '../../shared/api'
import { runPerRecord, type BulkRun } from './bulkActions'

/** Records read per request when gathering a whole model. */
const PAGE = 100

/** Reasons that stop every record alike, so marking the rest would fail too. */
const STOPPING_REASONS = new Set(['schema_locked', 'changes_pending'])

/**
 * The IDs of every record of a model, read a page at a time so each
 * request fits the server's time limits.
 */
export async function modelRecordIds(modelId: string): Promise<string[]> {
  const ids: string[] = []

  for (;;) {
    const page = await operation<{ records: { id: string }[]; total: number }>('records.list', {
      modelId,
      limit: PAGE,
      offset: ids.length,
    })
    ids.push(...page.records.map((record) => record.id))

    if (page.records.length < PAGE || ids.length >= page.total) return ids
  }
}

/** How marking went: the run's counts, and the reason that stopped it, if one did. */
export interface InitialDataRun extends BulkRun {
  stoppedBy: string | null
}

/**
 * Marks records as initial data, or takes the mark off, one engine
 * operation per record as the bulk actions run. A locked structure or
 * pending changes refuse every record alike, so they stop the run instead
 * of skipping each record in turn, and the result names the reason.
 */
export async function setInitialData(
  ids: readonly string[],
  marking: boolean,
  onProgress?: (done: number, total: number) => void,
): Promise<InitialDataRun> {
  let stoppedBy: string | null = null
  const run = await runPerRecord(
    ids,
    async (recordId) => {
      try {
        await operation(marking ? 'seeders.mark' : 'seeders.unmark', { recordId })
      } catch (error) {
        if (error instanceof ApiError && STOPPING_REASONS.has(error.reason ?? '')) {
          stoppedBy = error.reason
          throw new Error(error.reason ?? '', { cause: error })
        }

        throw error
      }
    },
    onProgress,
  )

  return { ...run, stoppedBy }
}

/** What a run's toast says: message keys with their counts, a reason, and a tone. */
export interface InitialDataMessage {
  keys: [key: string, count: number][]
  reason: string | null
  stopped: boolean
  tone: 'success' | 'warning' | 'error'
}

/**
 * The toast for a run: how many were marked (or unmarked) and how many
 * were refused or skipped; when it stopped, how far it got and why.
 */
export function initialDataMessage(run: InitialDataRun, marking: boolean): InitialDataMessage {
  const key = marking ? 'marked' : 'unmarked'
  const done = run.done.length

  if (run.failed) {
    return {
      keys: [[`panel.records.initialData.${key}Stopped`, done]],
      reason: run.stoppedBy,
      stopped: true,
      tone: done === 0 ? 'error' : 'warning',
    }
  }

  const keys: [string, number][] = [[`panel.records.initialData.${key}Count`, done]]

  if (run.invalid.length > 0) keys.push(['panel.pending.refusedCount', run.invalid.length])
  if (run.skipped.length > 0) keys.push(['panel.pending.skippedCount', run.skipped.length])

  return {
    keys,
    reason: null,
    stopped: false,
    tone: done === 0 ? 'error' : keys.length > 1 ? 'warning' : 'success',
  }
}
