import { describe, expect, it } from 'vitest'
import {
  avatarColor,
  formatCalendarDate,
  formatDateTime,
  formatRelativeTime,
  formatShortDate,
  initials,
  regionalLocale,
  type DateDisplay,
} from './format'

const display = (overrides: Partial<DateDisplay> = {}): DateDisplay => ({
  locale: 'en',
  region: 'en-US',
  dateFormat: 'system',
  clock24: false,
  timeZone: 'UTC',
  ...overrides,
})

describe('formatDateTime', () => {
  it('reads stored timestamps and ISO 8601 as UTC', () => {
    expect(formatDateTime('2026-11-14 12:00:00', display())).toBe('Nov 14, 2026 12:00 PM')
    expect(formatDateTime('2026-11-14T12:00:00Z', display())).toBe('Nov 14, 2026 12:00 PM')
  })

  it.each([
    ['dmy', '14/11/2026 13:05'],
    ['mdy', '11/14/2026 13:05'],
    ['ymd', '2026-11-14 13:05'],
  ] as const)('writes the %s order with a 24-hour clock', (dateFormat, expected) => {
    expect(formatDateTime('2026-11-14T13:05:00Z', display({ dateFormat, clock24: true }))).toBe(
      expected,
    )
  })

  it('shows the moment in the chosen time zone, across midnight', () => {
    const moment = '2026-11-14T23:30:00Z'

    expect(formatDateTime(moment, display({ dateFormat: 'ymd', timeZone: 'Europe/Madrid' }))).toBe(
      '2026-11-15 12:30 AM',
    )
    expect(
      formatDateTime(
        moment,
        display({ dateFormat: 'ymd', clock24: true, timeZone: 'America/New_York' }),
      ),
    ).toBe('2026-11-14 18:30')
  })

  it('uses the region for the automatic format', () => {
    expect(
      formatDateTime('2026-11-14T08:00:00Z', display({ region: 'en-GB', clock24: true })),
    ).toBe('14 Nov 2026 08:00')
  })

  it("writes the panel's language in the automatic format, whatever the region", () => {
    expect(formatDateTime('2026-11-14T08:00:00Z', display({ locale: 'ca', clock24: true }))).toBe(
      '14 de nov. 2026 8:00',
    )
    expect(
      formatDateTime(
        '2026-11-14T08:00:00Z',
        display({ locale: 'es', region: 'ca-ES', clock24: true }),
      ),
    ).toBe('14 nov 2026 8:00')
  })

  it('returns values it cannot read as they are', () => {
    expect(formatDateTime('soon', display())).toBe('soon')
  })
})

describe('formatCalendarDate', () => {
  it('keeps the written day in every time zone', () => {
    expect(formatCalendarDate('2026-11-14', display({ timeZone: 'Pacific/Honolulu' }))).toBe(
      'Nov 14, 2026',
    )
    expect(formatCalendarDate('2026-11-14', display({ dateFormat: 'dmy' }))).toBe('14/11/2026')
  })

  it('returns values it cannot read as they are', () => {
    expect(formatCalendarDate('soon', display())).toBe('soon')
  })
})

describe('formatShortDate', () => {
  it("writes the region's short month and day, or the chosen order without the year", () => {
    expect(formatShortDate('2026-08-24', display())).toBe('Aug 24')
    expect(formatShortDate('2026-08-24', display({ region: 'en-GB' }))).toBe('24 Aug')
    expect(formatShortDate('2026-08-24', display({ dateFormat: 'dmy' }))).toBe('24/08')
    expect(formatShortDate('2026-08-24', display({ dateFormat: 'mdy' }))).toBe('08/24')
    expect(formatShortDate('2026-08-24', display({ dateFormat: 'ymd' }))).toBe('08-24')
    expect(formatShortDate('not a date', display())).toBe('not a date')
  })
})

describe('regionalLocale', () => {
  it("gives the panel's language the browser's region", () => {
    expect(regionalLocale({ locale: 'en', region: 'en-GB' })).toBe('en-GB')
    expect(regionalLocale({ locale: 'ca', region: 'en-US' })).toBe('ca-US')
    expect(regionalLocale({ locale: 'es', region: 'es' })).toBe('es-ES')
    expect(regionalLocale({ locale: 'ca', region: 'not a region' })).toBe('ca')
  })
})

describe('formatRelativeTime', () => {
  const now = new Date('2026-11-15T12:00:00Z')

  it.each([
    ['2026-11-15T11:59:30Z', 'now'],
    ['2026-11-15T11:58:00Z', '2 min. ago'],
    ['2026-11-15 09:00:00', '3 hr. ago'],
    ['2026-11-14T08:00:00Z', 'yesterday'],
    ['2026-11-14T00:05:00Z', 'yesterday'],
  ])('says %j changed %j', (value, expected) => {
    expect(formatRelativeTime(value, display(), now)).toBe(expected)
  })

  it('counts calendar days in the chosen time zone', () => {
    const lateNight = new Date('2026-11-15T00:30:00Z')

    expect(formatRelativeTime('2026-11-14T22:00:00Z', display(), lateNight)).toBe('yesterday')
    expect(
      formatRelativeTime(
        '2026-11-14T22:00:00Z',
        display({ timeZone: 'America/New_York' }),
        lateNight,
      ),
    ).toBe('2 hr. ago')
  })

  it('shows older changes as a date, with the year when it is another one', () => {
    expect(formatRelativeTime('2026-11-13T23:00:00Z', display(), now)).toBe('Nov 13')
    expect(formatRelativeTime('2025-11-02T12:00:00Z', display(), now)).toBe('Nov 2, 2025')
    expect(formatRelativeTime('2026-11-13T23:00:00Z', display({ dateFormat: 'dmy' }), now)).toBe(
      '13/11/2026',
    )
  })
})

describe('initials', () => {
  it.each([
    ['Ada Lovelace', 'AL'],
    ['ada', 'A'],
    ['  Grace Brewster Hopper ', 'GB'],
    ['', ''],
  ])('reads %j as %j', (name, expected) => {
    expect(initials(name)).toBe(expected)
  })
})

describe('avatarColor', () => {
  it('gives the same name the same colour, whatever its case or spaces', () => {
    expect(avatarColor('Ada Lovelace')).toBe(avatarColor('  ada lovelace '))
    expect(avatarColor('Ada Lovelace')).toMatch(
      /^color-mix\(in srgb, var\(--color-type-[a-z]+\) 78%, black\)$/,
    )
  })

  it('spreads different names over several colours', () => {
    const names = ['Ada', 'Grace', 'Edsger', 'Barbara', 'Alan', 'Margaret', 'Donald', 'Frances']
    expect(new Set(names.map(avatarColor)).size).toBeGreaterThan(3)
  })
})
