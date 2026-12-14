import { ApiError } from '../../shared/api'
import type { RecordEditor } from './types'

/**
 * A change refused because the record's draft changed since the form read
 * it (`changed`): its `version` now, when it changed, and who changed it
 * (null once they no longer exist, or for a token whose name the person
 * does not see).
 */
export interface RecordConflict {
  version: number
  updatedAt: string
  updatedBy: RecordEditor | null
}

/** The conflict behind a refused change, or null when it was refused for another reason. */
export function recordConflict(error: unknown): RecordConflict | null {
  if (!(error instanceof ApiError) || error.reason !== 'changed') return null

  const { version, updatedAt, updatedBy } = error.details

  if (typeof version !== 'number' || typeof updatedAt !== 'string') return null

  return { version, updatedAt, updatedBy: isEditor(updatedBy) ? updatedBy : null }
}

/**
 * The name of the person who holds the record, when a change was refused
 * because someone else is editing it (`locked`); null otherwise.
 */
export function recordHolder(error: unknown): string | null {
  if (!(error instanceof ApiError) || error.reason !== 'locked') return null

  const holder = error.details.holder

  return typeof holder === 'object' &&
    holder !== null &&
    'name' in holder &&
    typeof holder.name === 'string'
    ? holder.name
    : null
}

function isEditor(value: unknown): value is RecordEditor {
  return (
    typeof value === 'object' &&
    value !== null &&
    'type' in value &&
    (value.type === 'user' || value.type === 'token') &&
    'name' in value &&
    (value.name === null || typeof value.name === 'string')
  )
}
