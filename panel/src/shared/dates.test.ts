import { describe, expect, it } from 'vitest'
import { utcToZonedInput, zonedInputToUtc } from './dates'

describe('dates', () => {
  it('shows a stored moment as the wall-clock time of the chosen time zone', () => {
    expect(utcToZonedInput('2026-11-14T09:30:00Z', 'Europe/Madrid')).toBe('2026-11-14T10:30')
    expect(utcToZonedInput('2026-07-14T09:30:00Z', 'Europe/Madrid')).toBe('2026-07-14T11:30')
    expect(utcToZonedInput('2026-11-14T02:00:00Z', 'America/Los_Angeles')).toBe('2026-11-13T18:00')
  })

  it('stores a wall-clock time of the chosen time zone in UTC', () => {
    expect(zonedInputToUtc('2026-11-14T10:30', 'Europe/Madrid')).toBe('2026-11-14T09:30:00Z')
    expect(zonedInputToUtc('2026-07-14T11:30', 'Europe/Madrid')).toBe('2026-07-14T09:30:00Z')
    expect(zonedInputToUtc('2026-11-14T10:30', 'UTC')).toBe('2026-11-14T10:30:00Z')
  })

  it('round-trips moments around a change to daylight saving time', () => {
    for (const moment of ['2026-03-29T00:30:00Z', '2026-03-29T01:30:00Z', '2026-10-25T02:30:00Z']) {
      expect(zonedInputToUtc(utcToZonedInput(moment, 'Europe/Madrid'), 'Europe/Madrid')).toBe(
        moment,
      )
    }
  })

  it('refuses values that are not dates', () => {
    expect(utcToZonedInput('soon', 'UTC')).toBe('')
    expect(zonedInputToUtc('', 'UTC')).toBeNull()
  })
})
