/**
 * Conversions between stored UTC moments (`2026-11-14T09:30:00Z`) and the
 * wall-clock time of a time zone that a `datetime-local` control shows
 * (`2026-11-14T10:30`), so people type times in the zone they chose.
 */

/** The calendar date and wall-clock time of `date` in `timeZone`. */
export function zonedParts(
  date: Date,
  timeZone: string,
): { year: number; month: number; day: number; hour: number; minute: number; second: number } {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone,
    hourCycle: 'h23',
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
    hour: 'numeric',
    minute: 'numeric',
    second: 'numeric',
  }).formatToParts(date)
  const part = (type: Intl.DateTimeFormatPartTypes): number =>
    Number(parts.find((item) => item.type === type)?.value ?? 0)

  return {
    year: part('year'),
    month: part('month'),
    day: part('day'),
    hour: part('hour'),
    minute: part('minute'),
    second: part('second'),
  }
}

/** How far `timeZone` is ahead of UTC at `time`, in milliseconds. */
export function offsetAt(time: number, timeZone: string): number {
  const { year, month, day, hour, minute, second } = zonedParts(new Date(time), timeZone)

  return Date.UTC(year, month - 1, day, hour, minute, second) - Math.floor(time / 1000) * 1000
}

const pad = (part: number): string => String(part).padStart(2, '0')

export function utcToZonedInput(value: string, timeZone: string): string {
  const date = new Date(value)

  if (Number.isNaN(date.getTime())) return ''

  const { year, month, day, hour, minute } = zonedParts(date, timeZone)

  return `${year}-${pad(month)}-${pad(day)}T${pad(hour)}:${pad(minute)}`
}

/**
 * The UTC moment of a wall-clock time in `timeZone`. A time that a change
 * to daylight saving time skips is read with the offset before the change.
 */
export function zonedInputToUtc(value: string, timeZone: string): string | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(value)

  if (!match) return null

  const [year, month, day, hour, minute, second] = match.slice(1).map((part) => Number(part ?? 0))
  const wall = Date.UTC(year ?? 0, (month ?? 1) - 1, day ?? 1, hour ?? 0, minute ?? 0, second ?? 0)

  if (Number.isNaN(wall)) return null

  // The offset at the wall time read as UTC is close; checking it again at
  // the result settles times near a change of offset.
  const first = wall - offsetAt(wall, timeZone)
  const moment = wall - offsetAt(first, timeZone)

  return `${new Date(moment).toISOString().slice(0, 19)}Z`
}
