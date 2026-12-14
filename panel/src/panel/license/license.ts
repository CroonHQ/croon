import type { ProStatus, ReleaseSummary } from '../updates/updates'

/**
 * The Pro key as `license.get` answers it: the last four characters of
 * the key, whether the license service activated it, the domains its
 * token covers, when the service last answered, and why the last attempt
 * to reach it failed, if it did.
 */
export interface License {
  key: string
  activated: boolean
  domains: string[]
  checkedAt: string
  error: string | null
}

/** The page on croon.dev that says what Croon Pro adds and sells its license keys. */
export const PRO_URL = 'https://croon.dev/pro'

/** Reasons the service gave no answer, after which the last token stays. */
const UNANSWERED = ['unreachable', 'unavailable']

/**
 * What the screen says about the key's state, as a translation key under
 * `panel.license.states`: activated for its domains, activated with no
 * domain yet, refused by the service, or kept while the service is
 * unreachable.
 */
export function licenseState(
  license: License,
): 'activated' | 'noDomain' | 'refused' | 'unanswered' {
  if (license.error !== null && UNANSWERED.includes(license.error)) return 'unanswered'
  if (!license.activated) return license.error === null ? 'noDomain' : 'refused'

  return 'activated'
}

/**
 * The window event the panel fires when the key changes, so a package that
 * shows the activation (Pro's notice) loads it again.
 */
export const LICENSE_CHANGED = 'croon:license-changed'

/** The last check for the Pro release the key offers, within a day. */
export interface ProCheck {
  /** ISO 8601, UTC. */
  checkedAt: string
  /** Why the check failed, such as `unreachable` or `invalid_key`; null when it worked. */
  error: string | null
  /** The version the key offers for this Croon, installable or not. */
  latest: string | null
  /** That release, when it can be installed: newer than a loaded Pro, or any otherwise. */
  available: ReleaseSummary | null
}

export type ProInstallStage = 'download' | 'verify' | 'extract' | 'install' | 'done'

/** A Pro release being installed (`pro.install`). */
export interface ProInstallJob {
  id: string
  kind: 'pro.install'
  state: 'checking' | 'converting' | 'done' | 'cancelled' | 'failed'
  input: { version: string }
  progress: { processed: number; total: number }
  report: { stage: ProInstallStage; from: string | null; release: ReleaseSummary }
  /** Why the last batch could not advance, such as `download_failed`. */
  error: string | null
}

/** What `pro.status` answers. */
export interface ProInstallStatus {
  installed: ProStatus | null
  check: ProCheck | null
  job: ProInstallJob | null
  /** What this server lacks to install Pro: `zip`, `writable`, `storage`. */
  requirements: string[]
}
