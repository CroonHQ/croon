import { describe, expect, it } from 'vitest'
import {
  formatOffset,
  matchesTimeZone,
  supportedTimeZones,
  timeZoneName,
  timeZoneOption,
  timeZoneOptions,
} from './timeZones'

const WINTER = new Date('2026-01-15T12:00:00Z')
const SUMMER = new Date('2026-07-15T12:00:00Z')

describe('time zones', () => {
  it('writes offsets with a sign, hours, and minutes', () => {
    expect(formatOffset(0)).toBe('+00:00')
    expect(formatOffset(60)).toBe('+01:00')
    expect(formatOffset(330)).toBe('+05:30')
    expect(formatOffset(-210)).toBe('-03:30')
    expect(formatOffset(-600)).toBe('-10:00')
  })

  it('names the place of a zone', () => {
    expect(timeZoneName('Europe/Madrid')).toBe('Madrid')
    expect(timeZoneName('America/Argentina/Buenos_Aires')).toBe('Buenos Aires')
    expect(timeZoneName('UTC')).toBe('UTC')
  })

  it('labels a zone with its offset at the date, following daylight saving time', () => {
    expect(timeZoneOption('Europe/Madrid', WINTER).label).toBe('(UTC+01:00) Madrid — Europe/Madrid')
    expect(timeZoneOption('Europe/Madrid', SUMMER).label).toBe('(UTC+02:00) Madrid — Europe/Madrid')
    expect(timeZoneOption('Asia/Kolkata', WINTER).offsetMinutes).toBe(330)
    expect(timeZoneOption('America/St_Johns', WINTER).offset).toBe('-03:30')
    expect(timeZoneOption('UTC', SUMMER).label).toBe('(UTC+00:00) UTC')
  })

  it('sorts zones west to east, then by name', () => {
    const zones = ['Europe/Paris', 'UTC', 'America/New_York', 'Europe/Madrid', 'Asia/Tokyo']

    expect(timeZoneOptions(zones, WINTER).map((option) => option.id)).toEqual([
      'America/New_York',
      'UTC',
      'Europe/Madrid',
      'Europe/Paris',
      'Asia/Tokyo',
    ])
  })

  it('finds zones by city, region, IANA name, or offset', () => {
    const madrid = timeZoneOption('Europe/Madrid', WINTER)
    const kolkata = timeZoneOption('Asia/Kolkata', WINTER)
    const buenosAires = timeZoneOption('America/Argentina/Buenos_Aires', WINTER)

    expect(matchesTimeZone(madrid, '')).toBe(true)
    expect(matchesTimeZone(madrid, 'madr')).toBe(true)
    expect(matchesTimeZone(madrid, 'EUROPE')).toBe(true)
    expect(matchesTimeZone(madrid, 'europe/madrid')).toBe(true)
    expect(matchesTimeZone(buenosAires, 'buenos aires')).toBe(true)
    expect(matchesTimeZone(buenosAires, 'Buenos_Aires')).toBe(true)
    expect(matchesTimeZone(madrid, 'paris')).toBe(false)

    for (const query of ['+1', '+01', '+01:00', 'UTC+1', 'utc +01:00', 'GMT+1']) {
      expect(matchesTimeZone(madrid, query), query).toBe(true)
      expect(matchesTimeZone(kolkata, query), query).toBe(false)
    }

    expect(matchesTimeZone(kolkata, '+5:30')).toBe(true)
    expect(matchesTimeZone(kolkata, 'UTC+0530')).toBe(true)
    expect(matchesTimeZone(kolkata, '+05:')).toBe(true)
    expect(matchesTimeZone(madrid, '-1')).toBe(false)
  })

  it('lists the browser’s zones with UTC and without Factory', () => {
    const zones = supportedTimeZones()

    expect(zones[0]).toBe('UTC')
    expect(zones).toContain('Europe/Madrid')
    expect(zones).not.toContain('Factory')
    expect(new Set(zones).size).toBe(zones.length)
  })
})
