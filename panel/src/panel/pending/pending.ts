import type { Model } from '../schema/types'

/** Records `records.publishMany` takes at a time, as the server allows. */
export const PUBLISH_BATCH = 25

/** Who last changed a record: a person, or an API token named only to those who manage tokens. */
export interface PendingEditor {
  type: 'user' | 'token'
  name: string | null
}

/** A record with changes the site does not show yet, as `records.pending` lists it. */
export interface PendingRecord {
  id: string
  /** The model's API name, for the record's address. */
  model: string
  modelId: string
  title: string
  /** `draft`: never published; `unpublished`: taken off the site, then edited; `changed`: published, with newer changes. */
  status: 'draft' | 'unpublished' | 'changed'
  updatedAt: string
  updatedBy: PendingEditor | null
}

export interface PendingPage {
  records: PendingRecord[]
  total: number
  models: { id: string; pending: number }[]
}

/** How publishing one record went, as `records.publishMany` answers. */
export type PublishResult =
  | { id: string; status: 'published' | 'not_found' | 'converting' | 'changed' }
  | { id: string; status: 'invalid'; errors: Record<string, string> }

/** `items` in consecutive groups of at most `size`. */
export function batches<T>(items: readonly T[], size: number): T[][] {
  const groups: T[][] = []

  for (let start = 0; start < items.length; start += size) {
    groups.push(items.slice(start, start + size))
  }

  return groups
}

/**
 * Publishes `ids` a batch at a time, one request after another so each fits
 * the server's time limits, reporting how many were sent so far. A batch
 * that fails stops the rest: the results of the batches before it are kept
 * and `failed` says it stopped.
 */
export async function publishInBatches(
  ids: readonly string[],
  publish: (batch: string[]) => Promise<PublishResult[]>,
  onProgress: (done: number, total: number) => void = () => undefined,
  size = PUBLISH_BATCH,
): Promise<{ results: PublishResult[]; failed: boolean }> {
  const results: PublishResult[] = []

  onProgress(0, ids.length)

  for (const batch of batches(ids, size)) {
    try {
      results.push(...(await publish(batch)))
    } catch {
      return { results, failed: true }
    }

    onProgress(results.length, ids.length)
  }

  return { results, failed: false }
}

/**
 * How publishing went: records published, records that need fixes
 * (`invalid`), and records skipped for another reason (deleted meanwhile,
 * or a model being converted).
 */
export function tally(results: readonly PublishResult[]): {
  published: number
  invalid: number
  skipped: number
} {
  const count = (statuses: PublishResult['status'][]): number =>
    results.filter((result) => statuses.includes(result.status)).length

  return {
    published: count(['published']),
    invalid: count(['invalid']),
    skipped: count(['not_found', 'converting']),
  }
}

/**
 * What keeps a record from being published, from the errors of
 * `records.publish`: the fields to complete (by label, each once, in the
 * model's order; a value inside blocks names its field) and the languages
 * the record must add (`locales.{code}`).
 */
export function publishProblems(
  errors: Record<string, string>,
  model: Model | undefined,
): { fields: string[]; locales: string[] } {
  const apiKeys = new Set<string>()
  const locales: string[] = []

  for (const key of Object.keys(errors)) {
    const [first, second] = key.split('.')

    if (first === 'locales' && second) locales.push(second)
    else if (first) apiKeys.add(first)
  }

  const known = (model?.fields ?? []).filter((field) => apiKeys.has(field.apiKey))
  const unknown = [...apiKeys].filter((apiKey) => !known.some((field) => field.apiKey === apiKey))

  return { fields: [...known.map((field) => field.label), ...unknown], locales }
}
