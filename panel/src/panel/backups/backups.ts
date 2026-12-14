import { config } from '../../shared/config'

/** What a backup holds besides its database: files of each part. */
export interface BackupCounts {
  schema: number
  project: number
  private: number
  media: number
}

/**
 * Why a backup was made: by hand (Settings › Backups or `backups.create`),
 * before applying schema changes, with how many were pending, or before
 * restoring another backup.
 */
export type BackupReason =
  { kind: 'manual' } | { kind: 'schema'; changes: number } | { kind: 'restore' }

/** How many models (singletons included) and records there are. */
export interface ContentCount {
  models: number
  records: number
}

/** A finished backup, as `backups.list` lists it. */
export interface Backup {
  file: string
  job: string
  /** ISO 8601, UTC. */
  createdAt: string
  bytes: number
  driver: 'sqlite' | 'mysql'
  /** Whether it holds the media library's originals. */
  media: boolean
  counts: BackupCounts
  /** Why it was made; null for backups made before Croon kept it. */
  reason: BackupReason | null
  /** The last verification, or null if it was never verified. */
  verification: { at: string; valid: boolean } | null
  /** What content it holds; null for backups made before Croon counted it. */
  content: ContentCount | null
  /** When it was uploaded, or null for one made here. */
  uploadedAt: string | null
  /** Whether another installation made it. */
  otherInstallation: boolean
}

/** A problem a verification found, by path in the archive. */
export interface BackupProblem {
  path: string
  problem: 'missing' | 'size' | 'checksum' | 'unexpected' | 'unreadable'
}

/**
 * A backup being made (`backups.create`), verified (`backups.verify`), or
 * restored (`backups.restore`).
 */
export interface BackupJob {
  id: string
  kind: 'backups.create' | 'backups.verify' | 'backups.restore'
  state: 'converting' | 'done' | 'cancelled' | 'failed'
  /** Making a backup: why, as the finished one keeps it. */
  input?: { reason?: BackupReason | null }
  progress: { processed: number; total: number }
  report: {
    file: string
    /** Making or restoring a backup: what it does now. */
    stage?: 'database' | 'files' | 'finish' | 'extract' | 'safety' | 'check' | 'swap' | 'done'
    /** Verifying: the problems found so far and how many there are. */
    problems?: BackupProblem[]
    problemCount?: number
    valid?: boolean
    /** Restoring: what it would lose (`unheld_files`). */
    files?: string[]
  }
  /** Why the last batch could not advance, such as `write_failed`. */
  error: string | null
}

/** What `backups.list` answers. */
export interface BackupList {
  backups: Backup[]
  job: BackupJob | null
  /** What content there is now. */
  content: ContentCount | null
  keep: number
  freeBytes: number | null
}

/** Whether `backups.run` still has batches to process. */
export function isRunning(job: BackupJob): boolean {
  return job.state === 'converting'
}

/**
 * Whether a job just made a backup the page checks next: one made by hand.
 * Applying schema changes checks its own.
 */
export function needsCheck(job: BackupJob): boolean {
  return (
    job.kind === 'backups.create' && job.state === 'done' && job.input?.reason?.kind === 'manual'
  )
}

/**
 * Progress in whole percent; null while a backup copies its database,
 * before it knows how many files it adds, and in the steps of a restore
 * that count nothing.
 */
export function progressPercent(job: BackupJob): number | null {
  const { processed, total } = job.progress

  if (total === 0) return isRunning(job) ? null : 100

  return Math.min(100, Math.floor((processed / total) * 100))
}

/**
 * What the job does now, as a key under `panel.backups.stages`: `database`,
 * `files`, `finish`, or `verify`, or, restoring, `extract`, `prepare` (the
 * backup's database), `safety` (the backup made before), `verify` (that
 * backup), or `swap`.
 */
export function stageOf(
  job: BackupJob,
): 'database' | 'files' | 'finish' | 'verify' | 'extract' | 'prepare' | 'safety' | 'swap' {
  if (job.kind === 'backups.verify') return 'verify'

  const stage = job.report.stage

  if (job.kind === 'backups.restore') {
    if (stage === 'database') return 'prepare'
    if (stage === 'check') return 'verify'

    return stage === 'safety' || stage === 'swap' ? stage : stage === 'done' ? 'swap' : 'extract'
  }

  // Done, until its check starts.
  if (stage === 'done') return 'finish'

  return stage === 'files' || stage === 'finish' ? stage : 'database'
}

/**
 * Whether the backup's file can be relied on, as its last check found it: a
 * key under `panel.backups.statuses`.
 */
export function statusOf(backup: Pick<Backup, 'verification'>): 'intact' | 'damaged' | 'unchecked' {
  if (backup.verification === null) return 'unchecked'

  return backup.verification.valid ? 'intact' : 'damaged'
}

/**
 * How the list says why a backup was made: a key under
 * `panel.backups.origins` with the count that picks its plural form, or
 * null when no reason was kept or it is one this panel does not know.
 */
export function reasonLabel(
  reason: BackupReason | null,
): { key: 'manual' | 'schema' | 'restore'; count: number } | null {
  switch (reason?.kind) {
    case 'manual':
    case 'restore':
      return { key: reason.kind, count: 1 }
    case 'schema':
      return { key: 'schema', count: reason.changes }
    default:
      return null
  }
}

/** Where a backup downloads from: the panel's session, never a token. */
export function downloadUrl(file: string): string {
  return `${config.apiBase}/admin/backups/${encodeURIComponent(file)}`
}

/**
 * Runs a job batch by batch until it stops running, its last run reports
 * an error, or `stopped` says to pause (the page closed). Each batch is
 * reported to `progress`, unless the loop was stopped meanwhile. Resolves
 * to the job as last seen.
 */
export async function runBackupJob(
  job: BackupJob,
  run: (id: string) => Promise<BackupJob>,
  progress: (job: BackupJob) => void,
  stopped: () => boolean,
): Promise<BackupJob> {
  let current = job

  while (isRunning(current) && current.error === null && !stopped()) {
    current = await run(current.id)

    if (stopped()) break

    progress(current)
  }

  return current
}
