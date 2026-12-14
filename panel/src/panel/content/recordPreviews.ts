import { shallowRef } from 'vue'
import { operation } from '../../shared/api'
import type { Asset } from '../media/types'
import type { Model } from '../schema/types'

/**
 * The preview images of records read so far, by record ID, as
 * `records.list` sends them for models with a preview image (null for a
 * record without one). Lists, pickers, and linked-record cards share them,
 * so a record chosen in a picker shows its image at once. A saved record's
 * preview is read again, and signing out forgets them all.
 */
const known = shallowRef<ReadonlyMap<string, Asset | null>>(new Map())

/** Keeps the previews of a `records.list` answer; an answer without them changes nothing. */
export function rememberPreviews(
  previews: Readonly<Record<string, Asset | null>> | undefined,
): void {
  if (!previews) return

  const next = new Map(known.value)

  for (const [id, asset] of Object.entries(previews)) next.set(id, asset)

  known.value = next
}

/** A record's preview image, or null when it has none or none was read. */
export function previewOf(recordId: string): Asset | null {
  return known.value.get(recordId) ?? null
}

/** Forgets every preview, as when the person signs out. */
export function forgetPreviews(): void {
  known.value = new Map()
}

/**
 * Reads again the preview of a record just saved, whose image may have
 * changed; until it arrives, the old one is forgotten. Models without a
 * preview image have none to read.
 */
export async function refreshPreview(
  model: Pick<Model, 'id' | 'previewImageField'>,
  recordId: string,
): Promise<void> {
  if (!model.previewImageField) return

  const next = new Map(known.value)
  next.delete(recordId)
  known.value = next

  try {
    const { previews } = await operation<{ previews?: Record<string, Asset | null> }>(
      'records.list',
      { modelId: model.id, ids: [recordId], limit: 1 },
    )
    rememberPreviews(previews)
  } catch {
    // Without it the record shows the neutral square until a list reads it.
  }
}
