/**
 * The time zones a person can choose, labelled with their current offset
 * from UTC ("(UTC+01:00) Madrid — Europe/Madrid"), sorted by offset, and
 * searchable by city, region, IANA name, or offset ("+1", "UTC+01:00").
 */
import { offsetAt } from './dates'
import { foldForSearch } from './search'

export interface TimeZoneOption {
  /** The IANA name, which is what is stored. */
  id: string
  /** Minutes ahead of UTC at the date the options were made for. */
  offsetMinutes: number
  /** The offset as written in labels: `+01:00`. */
  offset: string
  /** The readable place: `Buenos Aires` for `America/Argentina/Buenos_Aires`. */
  name: string
  label: string
}

/** Zones offered when the browser cannot list its own: one per common offset. */
export const FALLBACK_TIME_ZONES = [
  'UTC',
  'Pacific/Honolulu',
  'America/Anchorage',
  'America/Los_Angeles',
  'America/Denver',
  'America/Chicago',
  'America/New_York',
  'America/Sao_Paulo',
  'Atlantic/Azores',
  'Europe/London',
  'Europe/Madrid',
  'Europe/Athens',
  'Europe/Moscow',
  'Asia/Dubai',
  'Asia/Karachi',
  'Asia/Kolkata',
  'Asia/Bangkok',
  'Asia/Shanghai',
  'Asia/Tokyo',
  'Australia/Sydney',
  'Pacific/Auckland',
]

/** Every zone this browser knows, UTC included; `Factory` is no place, and the server refuses it. */
export function supportedTimeZones(): string[] {
  const zones =
    typeof Intl.supportedValuesOf === 'function'
      ? Intl.supportedValuesOf('timeZone')
      : FALLBACK_TIME_ZONES

  return [...new Set(['UTC', ...zones])].filter((zone) => zone !== 'Factory')
}

/** `+01:00`, `-03:30`, or `+00:00` for UTC. */
export function formatOffset(minutes: number): string {
  const sign = minutes < 0 ? '-' : '+'
  const absolute = Math.abs(minutes)
  const pad = (part: number): string => String(part).padStart(2, '0')

  return `${sign}${pad(Math.floor(absolute / 60))}:${pad(absolute % 60)}`
}

/** The place a zone names, without its region or underscores. */
export function timeZoneName(zone: string): string {
  return (zone.split('/').pop() ?? zone).replaceAll('_', ' ')
}

/** One zone at `date`, so its offset follows daylight saving time. */
export function timeZoneOption(zone: string, date = new Date()): TimeZoneOption {
  const offsetMinutes = Math.round(offsetAt(date.getTime(), zone) / 60_000)
  const offset = formatOffset(offsetMinutes)
  const name = timeZoneName(zone)

  return {
    id: zone,
    offsetMinutes,
    offset,
    name,
    label: name === zone ? `(UTC${offset}) ${zone}` : `(UTC${offset}) ${name} — ${zone}`,
  }
}

/** The zones at `date`, west to east, then by name. */
export function timeZoneOptions(zones: string[], date = new Date()): TimeZoneOption[] {
  return zones
    .map((zone) => timeZoneOption(zone, date))
    .sort(
      (a, b) =>
        a.offsetMinutes - b.offsetMinutes ||
        a.name.localeCompare(b.name) ||
        a.id.localeCompare(b.id),
    )
}

/** The offset a query asks for, such as `+1`, `-03:30`, or `UTC+5:30`, in minutes. */
function queriedOffset(query: string): number | null {
  const match = /^(?:utc|gmt)?([+-])(\d{1,2})(?::?(\d{2}))?$/.exec(query)

  if (!match) return null

  const minutes = Number(match[2]) * 60 + Number(match[3] ?? 0)

  return match[1] === '+' ? minutes : -minutes
}

const normalize = (text: string): string => foldForSearch(text.replaceAll('_', ' '))

/** Whether `option` answers `query`: a city, region, IANA name, or offset. */
export function matchesTimeZone(option: TimeZoneOption, query: string): boolean {
  const wanted = normalize(query)

  if (wanted === '') return true

  const compact = wanted.replaceAll(' ', '').replace('−', '-')
  const offset = queriedOffset(compact)

  if (offset !== null) return option.offsetMinutes === offset

  // An offset being typed, such as `+01:` or `utc-0`.
  const partialOffset = /^(?:utc|gmt)?([+-].*)$/.exec(compact)?.[1]

  if (partialOffset !== undefined) return option.offset.startsWith(partialOffset)

  return [option.id, option.name].some((text) => normalize(text).includes(wanted))
}
