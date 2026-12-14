/**
 * Decides which answers of a count that content writes change may be
 * shown, such as the top bar's pending changes. Publishing an edited record
 * saves it first and then publishes it: a count read between the two says
 * the record is pending, and showing it would flash the count for a moment
 * before the read after publishing hides it again. So only the answer of
 * the latest read counts, and only when no write started after it was sent
 * nor still runs; the write's own success reads the count again.
 */
export interface CountGate {
  /** A read is sent: returns its ticket, to hand to `accepts` with its answer. */
  begin(): number
  /** A write that may change the count starts or ends. */
  writing(running: boolean): void
  /** Whether the answer of the read with `ticket` may be shown. */
  accepts(ticket: number): boolean
}

export function createCountGate(): CountGate {
  // Moves on with every read sent and every write started, so an older
  // ticket means a newer read or a write has come since.
  let generation = 0
  let writes = 0

  return {
    begin: () => ++generation,
    writing(running) {
      if (running) {
        writes++
        generation++
      } else {
        writes = Math.max(0, writes - 1)
      }
    },
    accepts: (ticket) => ticket === generation && writes === 0,
  }
}
