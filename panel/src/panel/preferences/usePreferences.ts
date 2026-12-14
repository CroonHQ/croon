import { computed, shallowReadonly, shallowRef } from 'vue'
import { operation } from '../../shared/api'
import {
  formatCalendarDate,
  formatDateTime,
  formatRelativeTime,
  formatShortDate,
  type DateDisplay,
  type DateFormat,
} from '../../shared/format'
import { i18n, isLocale, setLocale, type Locale } from '../../shared/i18n'
import type { ListColumns } from '../schema/types'
import { useTheme, type Theme } from '../useTheme'

/** A person's preferences, as `account.preferences.get` returns them. */
export interface Preferences {
  theme: Theme
  /** Null keeps the language the browser shows: its own, or the one chosen before signing in. */
  language: string | null
  dateFormat: DateFormat
  /** Null follows the browser's region. */
  clock24: boolean | null
  /** An IANA name; null is the browser's. */
  timeZone: string | null
  /** The person's own record list columns, by model ID. */
  listColumns: Record<string, ListColumns>
}

/** What `account.preferences.update` takes: any preference, and columns to set or remove (null). */
export type PreferenceChanges = Partial<Omit<Preferences, 'listColumns'>> & {
  listColumns?: Record<string, ListColumns | null>
}

const { theme } = useTheme()
const defaults = (): Preferences => ({
  theme: theme.value,
  language: null,
  dateFormat: 'system',
  clock24: null,
  timeZone: null,
  listColumns: {},
})
const preferences = shallowRef<Preferences>(defaults())
let loaded = false

export function browserTimeZone(): string {
  return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
}

/** Whether this browser can show times in `zone`. */
export function isTimeZone(zone: string): boolean {
  try {
    new Intl.DateTimeFormat('en', { timeZone: zone })

    return true
  } catch {
    return false
  }
}

/**
 * The zone times are shown in: the chosen one, or the browser's when none is
 * chosen or this browser does not know it, so formatting never fails.
 */
export function displayTimeZone(chosen: string | null): string {
  return chosen !== null && isTimeZone(chosen) ? chosen : browserTimeZone()
}

function browserRegion(): string {
  return navigator.languages[0] ?? navigator.language
}

/** Whether the browser's region writes times on a 24-hour clock. */
export function regionUses24Hours(region = browserRegion()): boolean {
  const cycle = new Intl.DateTimeFormat(region, { hour: 'numeric' }).resolvedOptions().hourCycle

  return cycle === 'h23' || cycle === 'h24'
}

function apply(value: Preferences): void {
  preferences.value = value
  theme.value = value.theme

  if (isLocale(value.language)) setLocale(value.language)
}

function merge(current: Preferences, changes: PreferenceChanges): Preferences {
  const { listColumns: columnChanges = {}, ...rest } = changes
  const listColumns = Object.fromEntries(
    Object.entries({ ...current.listColumns, ...columnChanges }).filter(
      (entry): entry is [string, ListColumns] => entry[1] !== null,
    ),
  )

  return { ...current, ...rest, listColumns }
}

/** Changes waiting to be sent, and the callers waiting for their answer. */
interface Batch {
  changes: PreferenceChanges
  /** The panel language shown before the first of them, to return to if refused. */
  shown: Locale
  waiters: { resolve: () => void; reject: (error: unknown) => void }[]
}

/** The preferences as the server last answered them; what is shown adds the changes not answered yet. */
let saved = preferences.value
/** The changes the server is saving now. */
let sending: PreferenceChanges | null = null
/** Changes made meanwhile, sent together once the server answers. */
let queued: Batch | null = null
/** Counts sign-outs, so an answer for the person before is ignored. */
let resets = 0

/** Two sets of changes as one, the later ones winning. */
function combine(first: PreferenceChanges, then: PreferenceChanges): PreferenceChanges {
  const combined = { ...first, ...then }

  if (first.listColumns || then.listColumns) {
    combined.listColumns = { ...first.listColumns, ...then.listColumns }
  }

  return combined
}

/** What the panel shows: the saved preferences with every change not answered yet. */
function current(): Preferences {
  let value = saved

  if (sending) value = merge(value, sending)
  if (queued) value = merge(value, queued.changes)

  return value
}

/**
 * Sends the queued changes, one request at a time, so an older answer never
 * overwrites a newer choice; a refused request undoes only its own changes.
 */
async function send(): Promise<void> {
  const generation = resets

  while (queued) {
    const batch = queued

    queued = null
    sending = batch.changes

    try {
      const result = await operation<{ preferences: Preferences }>(
        'account.preferences.update',
        batch.changes,
      )

      if (generation !== resets) return

      saved = result.preferences
      sending = null
      apply(current())
      for (const waiter of batch.waiters) waiter.resolve()
    } catch (error) {
      if (generation !== resets) return

      sending = null
      apply(current())
      // An unset language left the panel as it was: show that one again.
      if (!isLocale(preferences.value.language)) setLocale(batch.shown)
      for (const waiter of batch.waiters) waiter.reject(error)
    }
  }
}

/**
 * The signed-in person's preferences, shared by the whole panel and stored
 * on the server, so they follow the person to every device. Changes show
 * at once and are undone if the server refuses them; changes made while
 * one saves are sent after it, together. On first use the browser's time
 * zone becomes the person's.
 */
export function usePreferences() {
  async function load(): Promise<void> {
    const result = await operation<{ preferences: Preferences }>('account.preferences.get')
    saved = result.preferences
    apply(current())
    loaded = true

    if (result.preferences.timeZone === null) {
      await update({ timeZone: browserTimeZone() }).catch(() => undefined)
    }
  }

  /** Shows `changes` at once and resolves once the server saved them, or rejects if it refused. */
  function update(changes: PreferenceChanges): Promise<void> {
    return new Promise((resolve, reject) => {
      if (queued) {
        queued.changes = combine(queued.changes, changes)
        queued.waiters.push({ resolve, reject })
      } else {
        queued = { changes, shown: i18n.global.locale.value, waiters: [{ resolve, reject }] }
      }

      apply(current())

      if (!sending) void send()
    })
  }

  /**
   * Forgets the person's preferences when they sign out; the theme and the
   * language stay, so the sign-in screen keeps them, until the next person's.
   * Changes not saved yet are dropped, and answers still on their way ignored.
   */
  function reset(): void {
    loaded = false
    resets += 1
    sending = null
    queued = null
    saved = defaults()
    preferences.value = saved
  }

  return {
    preferences: shallowReadonly(preferences),
    loaded: () => loaded,
    load,
    update,
    reset,
  }
}

/**
 * Formats dates and times as the person prefers: one place for every date
 * the panel shows.
 */
export function useDateFormat() {
  const display = computed<DateDisplay>(() => {
    const region = browserRegion()
    const value = preferences.value

    return {
      locale: i18n.global.locale.value,
      region,
      dateFormat: value.dateFormat,
      clock24: value.clock24 ?? regionUses24Hours(region),
      timeZone: displayTimeZone(value.timeZone),
    }
  })

  return {
    display,
    dateTime: (value: string): string => formatDateTime(value, display.value),
    calendarDate: (value: string): string => formatCalendarDate(value, display.value),
    shortDate: (value: string): string => formatShortDate(value, display.value),
    relative: (value: string, now?: Date): string => formatRelativeTime(value, display.value, now),
  }
}
