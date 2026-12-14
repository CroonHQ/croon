/** Where the code suggested in this tab waits for the recovery form. */
const STORAGE_KEY = 'croon.recoveryCode'

/** Letters and digits nobody misreads (no 0, O, 1, I, or L). */
const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'

/**
 * A code for the recovery file (`storage/recover`): 20 random characters
 * in groups of four, well past the server's minimum of 16 and too many to
 * guess. Only the person who writes it into the file and types it back
 * knows it.
 */
export function newRecoveryCode(
  fill: (values: Uint8Array<ArrayBuffer>) => void = (values) => crypto.getRandomValues(values),
): string {
  const values = new Uint8Array(20)
  fill(values)
  const characters = Array.from(values, (value) => ALPHABET[value % ALPHABET.length])
  const groups: string[] = []

  for (let start = 0; start < characters.length; start += 4) {
    groups.push(characters.slice(start, start + 4).join(''))
  }

  return groups.join('-')
}

/**
 * The code this tab suggested, made once and kept for the tab's life, so
 * the recovery form can fill it in after the page reloads.
 */
export function suggestedRecoveryCode(storage: Storage = sessionStorage): string {
  const kept = storage.getItem(STORAGE_KEY)

  if (kept !== null) return kept

  const code = newRecoveryCode()
  storage.setItem(STORAGE_KEY, code)

  return code
}

/** The code this tab suggested, if any, for the recovery form. */
export function keptRecoveryCode(storage: Storage = sessionStorage): string {
  return storage.getItem(STORAGE_KEY) ?? ''
}
