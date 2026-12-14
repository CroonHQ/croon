import type { Location } from '../schema/types'

/** What a text area of JSON holds: a value to send, nothing, or an error to show. */
export type JsonText = { kind: 'value'; value: unknown } | { kind: 'empty' } | { kind: 'invalid' }

/** Reads JSON typed by an editor; `null` is no value, as the field stores none. */
export function parseJsonText(text: string): JsonText {
  if (text.trim() === '') return { kind: 'empty' }

  try {
    const value: unknown = JSON.parse(text)

    return value === null ? { kind: 'empty' } : { kind: 'value', value }
  } catch {
    return { kind: 'invalid' }
  }
}

/** A JSON value as an editor reads it: indented by two spaces. */
export function formatJson(value: unknown): string {
  return value === null || value === undefined ? '' : JSON.stringify(value, null, 2)
}

/** Whether a colour is written as the field stores it: `#rrggbb`, or `#rrggbbaa` with alpha. */
export function isHexColor(value: string, alpha: boolean): boolean {
  return (alpha ? /^#(?:[0-9a-f]{6}|[0-9a-f]{8})$/i : /^#[0-9a-f]{6}$/i).test(value)
}

/**
 * A location from the two inputs of its editor, empty when both are, or
 * `undefined` while only one is filled or either is out of range.
 */
export function locationFrom(latitude: string, longitude: string): Location | null | undefined {
  if (latitude.trim() === '' && longitude.trim() === '') return null

  const lat = Number(latitude)
  const lng = Number(longitude)
  const valid =
    latitude.trim() !== '' && longitude.trim() !== '' && Math.abs(lat) <= 90 && Math.abs(lng) <= 180

  return valid ? { latitude: lat, longitude: lng } : undefined
}

/** Whether a value has the shape of a location. */
export function isLocation(value: unknown): value is Location {
  return (
    typeof value === 'object' &&
    value !== null &&
    typeof (value as Location).latitude === 'number' &&
    typeof (value as Location).longitude === 'number'
  )
}
