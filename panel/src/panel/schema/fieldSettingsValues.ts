import type { Field, FieldTypeName } from './types'

/**
 * Small pure edits of a field's settings object, shared by the parts of the
 * field dialog's settings. Each returns a new object and leaves its input
 * as it was.
 */

/** The settings with `key` set, or left out when `value` is null or empty. */
export function withOptional(
  settings: Record<string, unknown>,
  key: string,
  value: unknown,
): Record<string, unknown> {
  const rest = Object.fromEntries(Object.entries(settings).filter(([item]) => item !== key))

  return value === null || value === '' ? rest : { ...rest, [key]: value }
}

/** The model IDs a setting lists, such as `models` or `links`. */
export function listedIds(settings: Record<string, unknown>, key: string): string[] {
  const value = settings[key]

  return Array.isArray(value) ? value.filter((id): id is string => typeof id === 'string') : []
}

/** The settings with `id` added to, or removed from, the IDs `key` lists. */
export function withToggledId(
  settings: Record<string, unknown>,
  key: string,
  id: string,
  checked: boolean,
): Record<string, unknown> {
  const ids = checked
    ? [...listedIds(settings, key), id]
    : listedIds(settings, key).filter((item) => item !== id)

  return { ...settings, [key]: ids }
}

/** What every part of the field dialog's settings takes; the settings come as `v-model`. */
export interface FieldSettingsPartProps {
  type: FieldTypeName
  /** The other fields of the model, for settings that name one. */
  fields: readonly Field[]
  fieldError: (key: string) => string | undefined
}
