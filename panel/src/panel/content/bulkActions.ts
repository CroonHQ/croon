import { ApiError } from '../../shared/api'
import type { EditorRecord } from './types'

/** What can be done to several records of a list at once. */
export type BulkAction = 'publish' | 'unpublish' | 'duplicate' | 'delete'

/** What the person's role allows on the records' model. */
export interface BulkPermissions {
  publish: boolean
  create: boolean
  delete: boolean
}

/**
 * The actions that apply to every one of `records`: publishing needs a
 * version the site does not show yet, unpublishing a published version.
 * Any record can be duplicated or deleted.
 */
export function bulkActions(
  records: readonly Pick<EditorRecord, 'status'>[],
  can: BulkPermissions,
): BulkAction[] {
  if (records.length === 0) return []

  const actions: BulkAction[] = []

  if (can.publish && records.every((record) => record.status !== 'published')) {
    actions.push('publish')
  }
  if (can.publish && records.every((record) => record.status !== 'draft')) {
    actions.push('unpublish')
  }
  if (can.create) actions.push('duplicate')
  if (can.delete) actions.push('delete')

  return actions
}

/** How an action on several records went, one engine operation per record. */
export interface BulkRun {
  done: string[]
  /** Refused for what the record lacks, such as a required value before publishing. */
  invalid: string[]
  /** Refused for this record alone: deleted meanwhile, no longer allowed, or being converted. */
  skipped: string[]
  /** Refused because someone else is editing the record in the panel (Croon Pro). */
  locked: string[]
  /** An error unrelated to one record stopped the rest. */
  failed: boolean
}

/** Whether the server refused this record only, so the others can still go ahead. */
function refusedRecord(error: unknown): boolean {
  return error instanceof ApiError && [403, 404, 409].includes(error.status)
}

function lockedRecord(error: unknown): boolean {
  return error instanceof ApiError && error.status === 409 && error.reason === 'locked'
}

function invalidRecord(error: unknown): boolean {
  return error instanceof ApiError && error.status === 422
}

/**
 * Runs `run` on each of `ids`, one request after another so each fits the
 * server's time limits, reporting how many were handled so far.
 */
export async function runPerRecord(
  ids: readonly string[],
  run: (id: string) => Promise<unknown>,
  onProgress: (done: number, total: number) => void = () => undefined,
): Promise<BulkRun> {
  const result: BulkRun = { done: [], invalid: [], skipped: [], locked: [], failed: false }

  onProgress(0, ids.length)

  for (const [index, id] of ids.entries()) {
    try {
      await run(id)
      result.done.push(id)
    } catch (error) {
      if (invalidRecord(error)) result.invalid.push(id)
      else if (lockedRecord(error)) result.locked.push(id)
      else if (refusedRecord(error)) result.skipped.push(id)
      else return { ...result, failed: true }
    }

    onProgress(index + 1, ids.length)
  }

  return result
}
