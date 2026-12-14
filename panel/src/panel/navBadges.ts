import { shallowRef } from 'vue'
import { operation } from '../shared/api'
import type { SchemaStatus } from './schema/types'
import { offeredReleases, type UpdateCheckAnswer, type UpdateStatus } from './updates/updates'

/** A pill beside a sidebar item that says something waits on its screen. */
export interface NavBadge {
  /** What the pill shows: a count, a version, or `!`. */
  text: string
  tone: 'accent' | 'danger'
  /** Its meaning for assistive technology (`panel.nav.badges.*`) and its values. */
  label: { key: string; values?: Record<string, unknown> }
}

/**
 * Schema › Changes: the number of pending changes and seeders, or `!`
 * when the files cannot be read or differ in a way that lists nothing.
 * Seeders can be pending while the files are in sync.
 */
export function schemaChangesBadge(
  status: Pick<SchemaStatus, 'valid' | 'inSync'> | null,
  pending: number | null,
): NavBadge | null {
  if (status === null) return null
  if (!status.valid) return { text: '!', tone: 'danger', label: { key: 'invalidFiles' } }
  if (status.inSync && !(pending !== null && pending > 0)) return null

  return pending !== null && pending > 0
    ? {
        text: String(pending),
        tone: 'accent',
        label: { key: 'pendingChanges', values: { n: pending } },
      }
    : { text: '!', tone: 'accent', label: { key: 'unlistedChanges' } }
}

/**
 * Settings › Updates: `!` while an update stopped halfway keeps the site in
 * maintenance or while Pro is installed but not loaded, or one of its
 * extensions is not, else the newer version the last check found to
 * install: Croon's first, since a newer Pro may need it, then Pro's.
 */
export function updatesBadge(
  status: Pick<UpdateStatus, 'check' | 'maintenance' | 'pro' | 'proUpdate'> | null,
): NavBadge | null {
  if (status === null) return null
  // A restore does too, but waits on Settings › Backups.
  if (status.maintenance === 'update' || status.maintenance === 'rollback_failed')
    return { text: '!', tone: 'danger', label: { key: 'maintenance' } }
  if (status.pro?.loaded === false)
    return { text: '!', tone: 'danger', label: { key: 'proNotLoaded' } }
  if (status.pro?.extensions.some((extension) => !extension.loaded))
    return { text: '!', tone: 'danger', label: { key: 'extensionNotLoaded' } }

  const available = offeredReleases(status.check)[0]?.release

  if (available)
    return {
      text: available.version,
      tone: 'accent',
      label: { key: 'updateAvailable', values: { version: available.version } },
    }

  return status.proUpdate
    ? {
        // Without the version, which would cut "Updates" short in some languages.
        text: 'Pro',
        tone: 'accent',
        label: { key: 'proUpdateAvailable', values: { version: status.proUpdate } },
      }
    : null
}

const updateStatus = shallowRef<UpdateStatus | null>(null)

/**
 * Whether the panel should ask the release feed now: no check ran within
 * the last day (`check` is null), the server can make outbound requests,
 * and no update is under way.
 */
export function needsDailyCheck(
  status: Pick<UpdateStatus, 'check' | 'outbound' | 'job' | 'maintenance'>,
): boolean {
  return (
    status.check === null && status.outbound && status.job === null && status.maintenance === null
  )
}

/**
 * What the Updates pill and the dot on its Pro tab read: loaded once with
 * the sidebar for those who manage the project, which also checks for
 * updates when no check ran in the last day, and kept current by Settings
 * › Updates, which tells it each status it gets (`remember`), and its Pro
 * tab the Pro release there is to install (`rememberPro`).
 */
export function useUpdateBadge() {
  async function load(): Promise<void> {
    try {
      const status = await operation<UpdateStatus>('updates.status')
      updateStatus.value = status

      if (needsDailyCheck(status)) {
        updateStatus.value = {
          ...status,
          ...(await operation<UpdateCheckAnswer>('updates.check')),
        }
      }
    } catch {
      // Without a status or a check, the pill stays away; Updates says why.
    }
  }

  function remember(status: UpdateStatus): void {
    updateStatus.value = status
  }

  function rememberPro(version: string | null): void {
    if (updateStatus.value) updateStatus.value = { ...updateStatus.value, proUpdate: version }
  }

  return { status: updateStatus, load, remember, rememberPro }
}
