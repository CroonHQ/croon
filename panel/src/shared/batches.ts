/** The most IDs a list operation (`records.list`, `assets.list`) reads in one request. */
export const BATCH_SIZE = 100

/**
 * Reads `ids` in batches of at most `BATCH_SIZE`, in parallel, since list
 * operations refuse more IDs than one page holds. Resolves to each batch's
 * answer in the order of the batches, and rejects when any batch fails.
 */
export function inBatches<T>(
  ids: readonly string[],
  read: (batch: string[]) => Promise<T>,
): Promise<T[]> {
  const batches: string[][] = []

  for (let start = 0; start < ids.length; start += BATCH_SIZE) {
    batches.push(ids.slice(start, start + BATCH_SIZE))
  }

  return Promise.all(batches.map(read))
}
