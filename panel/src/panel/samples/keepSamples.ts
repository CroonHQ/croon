import type { BulkRun } from '../content/bulkActions'
import type { EditorRecord } from '../content/types'
import { batches } from '../pending/pending'

/** Records `samples.keep` takes at a time, as the server allows. */
export const KEEP_BATCH = 25

/** How keeping one record went, as `samples.keep` answers. */
export interface KeepResult {
  id: string
  status: 'kept' | 'not_sample' | 'not_found' | 'converting' | 'form_records'
}

/** Whether every one of `records` is a sample, so keeping them applies to all. */
export function allSamples(records: readonly Pick<EditorRecord, 'sample'>[]): boolean {
  return records.length > 0 && records.every((record) => record.sample)
}

/**
 * Keeps `ids` as real content a batch at a time, one request after another
 * so each fits the server's time limits, reporting how many were handled so
 * far. A record that was no longer a sample counts as done: it is what was
 * asked. A batch that fails stops the rest, keeping what was done.
 */
export async function keepInBatches(
  ids: readonly string[],
  keep: (batch: string[]) => Promise<KeepResult[]>,
  onProgress: (done: number, total: number) => void = () => undefined,
): Promise<BulkRun> {
  const run: BulkRun = { done: [], invalid: [], skipped: [], locked: [], failed: false }

  onProgress(0, ids.length)

  for (const batch of batches(ids, KEEP_BATCH)) {
    try {
      for (const { id, status } of await keep(batch)) {
        const list = status === 'kept' || status === 'not_sample' ? run.done : run.skipped
        list.push(id)
      }
    } catch {
      return { ...run, failed: true }
    }

    onProgress(run.done.length + run.skipped.length, ids.length)
  }

  return run
}
