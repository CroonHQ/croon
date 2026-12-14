import { readonly, ref } from 'vue'
import { onOperationRunning, operation } from '../../shared/api'
import { isContentWrite } from '../content/contentWrites'
import { createCountGate } from './countGate'
import type { PendingPage } from './pending'

const count = ref(0)
const gate = createCountGate()
let following = false

/**
 * How many records the signed-in person may publish have changes the site
 * does not show yet (`records.pending` with `limit: 0`, one query), shared
 * by the top bar's link and the Pending changes page, which refreshes it
 * after publishing so the link follows at once. An answer that a newer
 * read or a content write has overtaken is dropped (`countGate.ts`), so
 * saving and then publishing never flashes the count in between.
 */
export function usePendingCount() {
  if (!following) {
    following = true
    onOperationRunning((name, running) => {
      if (isContentWrite(name)) gate.writing(running)
    })
  }

  /** Counts them again; on failure, or when overtaken, keeps the last count. */
  async function refresh(): Promise<void> {
    const ticket = gate.begin()

    try {
      const total = (await operation<PendingPage>('records.pending', { limit: 0 })).total

      if (gate.accepts(ticket)) count.value = total
    } catch {
      // The link keeps its last count until the next refresh.
    }
  }

  /** Forgets the count, when nobody who may publish is signed in. */
  function clear(): void {
    count.value = 0
  }

  return { count: readonly(count), refresh, clear }
}
