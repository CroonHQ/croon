import type { EditorRecord } from './types'

/**
 * What the record editor's Publish button offers: a record the site does not
 * show yet is published, one with changes the site does not show has them
 * published, and one the site already shows as it is has nothing to publish.
 */
export type PublishAction = 'publish' | 'publishChanges' | 'published'

/** The Publish button's action for `status` (null for a record not saved yet), with or without unsaved edits. */
export function publishAction(
  status: EditorRecord['status'] | null,
  dirty: boolean,
): PublishAction {
  if (status === null || status === 'draft') return 'publish'

  return status === 'changed' || dirty ? 'publishChanges' : 'published'
}
