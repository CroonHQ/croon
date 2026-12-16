/** A check of the server, as the installer's: stable `id`, translated by the panel. */
export interface UpdateRequirement {
  id: string
  passed: boolean
  required: boolean
  value: string
}

/** What a signed manifest says about a release. */
export interface ReleaseSummary {
  version: string
  /** `YYYY-MM-DD`. */
  released: string
  php: string
  extensions: string[]
  notes: string | null
  archiveBytes: number
  unpackedBytes: number
  files: number
}

/** What the license key offers for a newer major: a Pro version, or why none. */
export interface ProOffer {
  version: string | null
  /** `no_license`, `no_release`, or why the license service did not say. */
  error: string | null
}

/** A release newer than this installation, with what it needs from the server. */
export type AvailableRelease = ReleaseSummary & { requirements: UpdateRequirement[] }

/** The outcome of the last check for updates, within a day. */
export interface UpdateCheck {
  /** ISO 8601, UTC. */
  checkedAt: string
  /** Why the check failed, such as `unreachable`; null when it worked. */
  error: string | null
  /** The latest version the feed names, newer or not. */
  latest: string | null
  /** The latest release when it is newer than this installation. */
  available: AvailableRelease | null
  /** A newer major version the loaded Croon Pro keeps this installation from, or null. */
  heldBack: string | null
  /** That newer major's release, with the Pro the license key offers for it. */
  next: (AvailableRelease & { pro: ProOffer | null }) | null
}

/** A release that can be installed; `pro` is the Pro version to install after it, when it needs one. */
export interface OfferedRelease {
  release: AvailableRelease
  pro: string | null
}

export type UpdateStage = 'download' | 'verify' | 'extract' | 'ready' | 'swap' | 'migrate' | 'done'

/** An update being installed (`updates.start` or `updates.upload`). */
export interface UpdateJob {
  id: string
  kind: 'updates.install'
  state: 'checking' | 'checked' | 'converting' | 'done' | 'cancelled' | 'failed'
  input: { version: string; source: 'feed' | 'upload' }
  progress: { processed: number; total: number }
  report: {
    stage: UpdateStage
    from: string
    release: ReleaseSummary
    /**
     * Once staged: files the update replaces, adds, and removes, and the
     * web server rule files it keeps because they were edited on the server.
     */
    changes?: { changed: number; added: number; removed: number; kept?: string[] }
  }
  /** Why the last batch could not advance, such as `download_failed`. */
  error: string | null
}

/** What `updates.status` answers. */
export interface UpdateStatus {
  version: string
  php: string
  feed: string
  /** Whether this installation trusts a release key. */
  trusted: boolean
  /** Whether this server can make outbound requests. */
  outbound: boolean
  /** How the code is updated (config.php `updates.mode`): by the panel, or by the project's deployment. */
  mode: 'builtin' | 'deployment'
  /** Whether the installation folder is a Git repository, whose updated files are committed and deployed. */
  repository: boolean
  requirements: UpdateRequirement[]
  check: UpdateCheck | null
  job: UpdateJob | null
  /** The last update, while its replaced files are kept for a rollback. */
  rollback: { from: string; to: string } | null
  /** Why maintenance mode is on, or null when it is off. */
  maintenance: 'update' | 'rollback_failed' | 'restoring' | 'restore' | null
  /** The Pro package: null when there is none, else whether it loaded and why not. */
  pro: ProStatus | null
  /** The Pro release the last check found to install, or null. */
  proUpdate: string | null
}

/**
 * Why the panel cannot install updates on this installation, or null when
 * it can: the project's deployment copies the code.
 */
export function updatesLock(status: Pick<UpdateStatus, 'mode'>): 'deployment' | null {
  return status.mode === 'deployment' ? 'deployment' : null
}

/**
 * The version an update installed in a Git repository's files, whose
 * changes the person still commits and deploys, or null: the installation
 * is not a repository, its code is deployed, or no update left its copies.
 */
export function installedInRepository(
  status: Pick<UpdateStatus, 'mode' | 'repository' | 'rollback'>,
): string | null {
  return status.repository && updatesLock(status) === null ? (status.rollback?.to ?? null) : null
}

/** What `updates.check` answers. */
export type UpdateCheckAnswer = Pick<UpdateStatus, 'proUpdate'> & { check: UpdateCheck }

/** Why the server did not load Pro (`ProRefused`). */
export type ProReason =
  | 'sodium_missing'
  | 'no_release_key'
  | 'signature_invalid'
  | 'manifest_invalid'
  | 'contract_mismatch'
  | 'croon_too_old'
  | 'file_missing'
  | 'file_modified'
  | 'entry_invalid'
  | 'register_failed'

export interface ProStatus {
  loaded: boolean
  version: string | null
  reason: ProReason | null
  /** The extensions a loaded Pro found, in the order they registered. */
  extensions: InstalledExtension[]
}

/** Why an extension was left out: by Pro as it read it, or by Croon as it registered. */
export type ExtensionReason =
  | 'manifest_invalid'
  | 'name_invalid'
  | 'contract_mismatch'
  | 'croon_too_old'
  | 'entry_invalid'
  | 'register_failed'

export interface InstalledExtension {
  name: string
  version: string | null
  loaded: boolean
  reason: ExtensionReason | null
}

/**
 * The error after which the next batch should simply be tried again: the
 * server answered with the code it had before the update until its cache
 * catches up.
 */
export const RETRIED_ERROR = 'old_code_running'

/** Whether `updates.run` (or `pro.run`) still has batches to process. */
export function isRunning(job: Pick<UpdateJob, 'state'>): boolean {
  return job.state === 'checking' || job.state === 'converting'
}

/**
 * The releases a check lets install: this major's, and the newer major's
 * when the license key offers the Pro for it.
 */
export function offeredReleases(
  check: Pick<UpdateCheck, 'available' | 'next'> | null,
): OfferedRelease[] {
  const offered: OfferedRelease[] = []

  if (check?.available) offered.push({ release: check.available, pro: null })
  if (check?.next?.pro?.version) offered.push({ release: check.next, pro: check.next.pro.version })

  return offered
}

/** The checks that fail and block updating. */
export function failedRequirements(requirements: UpdateRequirement[]): UpdateRequirement[] {
  return requirements.filter((requirement) => requirement.required && !requirement.passed)
}

/**
 * Progress in whole percent while downloading or checking files; null for
 * steps that take one request each (verifying, replacing the code,
 * updating the database).
 */
export function progressPercent(job: {
  progress: UpdateJob['progress']
  report: { stage: string }
}): number | null {
  const { processed, total } = job.progress
  const stage = job.report.stage

  if (stage !== 'download' && stage !== 'extract') return null
  if (total === 0) return 0

  return Math.min(100, Math.floor((processed / total) * 100))
}

/**
 * Runs an update (or a Pro install) batch by batch until it stops running, its last run
 * reports an error, or `stopped` says to pause (the page closed). After the
 * code is replaced, the server may answer once or twice from its old code
 * (`RETRIED_ERROR`): that batch is tried again after `wait`, up to
 * `retries` times. Each batch is reported to `progress`. Resolves to the
 * job as last seen.
 */
export async function runUpdateJob<Job extends Pick<UpdateJob, 'id' | 'state' | 'error'>>(
  job: Job,
  run: (id: string) => Promise<Job>,
  progress: (job: Job) => void,
  stopped: () => boolean,
  options: { wait?: () => Promise<void>; retries?: number } = {},
): Promise<Job> {
  const wait = options.wait ?? (() => new Promise<void>((resolve) => setTimeout(resolve, 3000)))
  let retries = options.retries ?? 10
  let current = job

  while (isRunning(current) && !stopped()) {
    if (current.error === RETRIED_ERROR && retries > 0) {
      retries--
      await wait()
    } else if (current.error !== null) {
      break
    }

    current = await run(current.id)

    if (stopped()) break

    progress(current)
  }

  return current
}
