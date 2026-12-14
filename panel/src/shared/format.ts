import { zonedParts } from './dates'

/**
 * How a person wants dates and times written: the panel's language (for
 * words such as "yesterday" and month names), the browser's region (for the
 * order of the automatic date format), the date order, a 24-hour or 12-hour
 * clock, and the time zone moments are shown in.
 */
export interface DateDisplay {
  locale: string
  region: string
  dateFormat: DateFormat
  clock24: boolean
  timeZone: string
}

/** `system` follows the browser's region; the others fix the order of day, month, and year. */
export type DateFormat = 'system' | 'dmy' | 'mdy' | 'ymd'

export const DATE_FORMATS: DateFormat[] = ['system', 'dmy', 'mdy', 'ymd']

/** Reads ISO 8601 (`2026-11-14T12:00:00Z`) and the stored UTC form (`2026-11-14 12:00:00`). */
function toDate(value: string): Date {
  return new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`)
}

const pad = (part: number): string => String(part).padStart(2, '0')

/**
 * The panel's language with the browser's region, for the automatic format:
 * British English writes "14 Nov 2026" and American English "Nov 14, 2026",
 * while a panel in Catalan names the month in Catalan whatever the region.
 */
export function regionalLocale(display: Pick<DateDisplay, 'locale' | 'region'>): string {
  try {
    const region = new Intl.Locale(display.region).maximize().region

    return new Intl.Locale(display.locale, region ? { region } : {}).toString()
  } catch {
    return display.locale
  }
}

/** A calendar date in the chosen order; `system` uses the region's medium style. */
function writeDate(
  date: { year: number; month: number; day: number },
  display: DateDisplay,
): string {
  const { year, month, day } = date

  switch (display.dateFormat) {
    case 'dmy':
      return `${pad(day)}/${pad(month)}/${year}`
    case 'mdy':
      return `${pad(month)}/${pad(day)}/${year}`
    case 'ymd':
      return `${year}-${pad(month)}-${pad(day)}`
    default:
      return new Intl.DateTimeFormat(regionalLocale(display), {
        dateStyle: 'medium',
        timeZone: 'UTC',
      }).format(Date.UTC(year, month - 1, day))
  }
}

function writeTime(date: Date, display: DateDisplay): string {
  return new Intl.DateTimeFormat(display.locale, {
    hour: 'numeric',
    minute: '2-digit',
    hourCycle: display.clock24 ? 'h23' : 'h12',
    timeZone: display.timeZone,
  }).format(date)
}

/** A moment as its date and time in the person's time zone, such as "16/11/2026 14:05". */
export function formatDateTime(value: string, display: DateDisplay): string {
  const date = toDate(value)

  if (Number.isNaN(date.getTime())) return value

  return `${writeDate(zonedParts(date, display.timeZone), display)} ${writeTime(date, display)}`
}

/**
 * Formats a calendar date (`2026-11-14`) as it was written, without moving it
 * to another day in any time zone.
 */
export function formatCalendarDate(value: string, display: DateDisplay): string {
  const [year, month, day] = value.split('-').map(Number)

  if (!year || !month || !day) return value

  return writeDate({ year, month, day }, display)
}

/**
 * A calendar date without its year, for chart axes: the region's short
 * month and day ("Aug 24", "24 Aug") for the automatic format, or the
 * chosen order of day and month ("24/08", "08/24", "08-24").
 */
export function formatShortDate(value: string, display: DateDisplay): string {
  const [year, month, day] = value.split('-').map(Number)

  if (!year || !month || !day) return value

  switch (display.dateFormat) {
    case 'dmy':
      return `${pad(day)}/${pad(month)}`
    case 'mdy':
      return `${pad(month)}/${pad(day)}`
    case 'ymd':
      return `${pad(month)}-${pad(day)}`
    default:
      return new Intl.DateTimeFormat(regionalLocale(display), {
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
      }).format(Date.UTC(year, month - 1, day))
  }
}

const MINUTE = 60_000
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR

/** Calendar days from `earlier` to `later` in `timeZone`. */
function calendarDaysBetween(earlier: Date, later: Date, timeZone: string): number {
  const day = (date: Date): number => {
    const { year, month, day } = zonedParts(date, timeZone)

    return Date.UTC(year, month - 1, day)
  }

  return Math.round((day(later) - day(earlier)) / DAY)
}

/**
 * How long ago something changed, for lists: "now", "2 min. ago", "3 hr.
 * ago" the same day, "yesterday" the day before (in the person's time
 * zone), then the date: a short one ("Nov 12", with the year when it is not
 * this year's) for the automatic format, or the chosen order.
 */
export function formatRelativeTime(value: string, display: DateDisplay, now = new Date()): string {
  const date = toDate(value)
  const elapsed = now.getTime() - date.getTime()
  const days = calendarDaysBetween(date, now, display.timeZone)
  const relative = new Intl.RelativeTimeFormat(display.locale, { numeric: 'auto', style: 'short' })

  if (elapsed < MINUTE) return relative.format(0, 'second')
  if (elapsed < HOUR) return relative.format(-Math.floor(elapsed / MINUTE), 'minute')
  if (days === 0) return relative.format(-Math.floor(elapsed / HOUR), 'hour')
  if (days === 1) return relative.format(-1, 'day')

  const parts = zonedParts(date, display.timeZone)

  if (display.dateFormat !== 'system') return writeDate(parts, display)

  return new Intl.DateTimeFormat(regionalLocale(display), {
    day: 'numeric',
    month: 'short',
    year: parts.year === zonedParts(now, display.timeZone).year ? undefined : 'numeric',
    timeZone: display.timeZone,
  }).format(date)
}

/** The colours avatars take, one of the field type families' each. */
const AVATAR_COLORS = ['blue', 'violet', 'green', 'amber', 'pink', 'cyan', 'orange', 'indigo']

/**
 * An avatar's background for a person, always the same for the same name,
 * so people tell each other apart at a glance in lists of who edited what.
 * Each colour is darkened a little so white initials stay legible.
 */
export function avatarColor(name: string): string {
  // FNV-1a: a short string hash whose low bits spread well.
  let hash = 2166136261

  for (const character of name.trim().toLocaleLowerCase()) {
    hash = Math.imul(hash ^ (character.codePointAt(0) ?? 0), 16777619) >>> 0
  }

  return `color-mix(in srgb, var(--color-type-${AVATAR_COLORS[hash % AVATAR_COLORS.length]}) 78%, black)`
}

/** Up to two initials of a name, for an avatar: "Ada Lovelace" → "AL". */
export function initials(name: string): string {
  return name
    .trim()
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => word.charAt(0).toLocaleUpperCase())
    .join('')
}
