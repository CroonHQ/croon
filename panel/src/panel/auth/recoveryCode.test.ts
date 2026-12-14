import { describe, expect, it } from 'vitest'
import { keptRecoveryCode, newRecoveryCode, suggestedRecoveryCode } from './recoveryCode'

/** A `Storage` held in memory, as the tab's session storage. */
function memoryStorage(): Storage {
  const items = new Map<string, string>()

  return {
    get length() {
      return items.size
    },
    clear: () => items.clear(),
    getItem: (key) => items.get(key) ?? null,
    key: (index) => [...items.keys()][index] ?? null,
    removeItem: (key) => void items.delete(key),
    setItem: (key, value) => void items.set(key, value),
  }
}

describe('recovery codes', () => {
  it('makes five groups of four characters nobody misreads', () => {
    const code = newRecoveryCode()

    expect(code).toMatch(/^[A-HJKMNP-Z2-9]{4}(-[A-HJKMNP-Z2-9]{4}){4}$/)
    expect(code.length).toBeGreaterThanOrEqual(16)
  })

  it('maps random bytes onto the alphabet', () => {
    expect(newRecoveryCode((values) => values.fill(0))).toBe('AAAA-AAAA-AAAA-AAAA-AAAA')
  })

  it('suggests one code per tab and keeps it for the form', () => {
    const storage = memoryStorage()

    expect(keptRecoveryCode(storage)).toBe('')

    const code = suggestedRecoveryCode(storage)

    expect(suggestedRecoveryCode(storage)).toBe(code)
    expect(keptRecoveryCode(storage)).toBe(code)
  })
})
