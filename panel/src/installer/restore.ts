import type { InstallPackage, RestoreJob } from './types'

/**
 * What the installer page does next with a restore: `run` another batch,
 * `confirm` the verified package, `retry` a batch that could not go on,
 * offer another package or finishing without one (`choose`) when it
 * failed for good or none started, or nothing once it is `done`.
 */
export type RestoreStep = 'run' | 'confirm' | 'retry' | 'choose' | 'done'

export function restoreStep(job: RestoreJob | null, installed: boolean): RestoreStep {
  if (installed || job?.state === 'done') return 'done'
  if (job === null || job.state === 'failed' || job.state === 'cancelled') return 'choose'
  if (job.state === 'checked') return 'confirm'

  return job.error === null ? 'run' : 'retry'
}

/**
 * The stage a restore is at, as a key under `install.restore.stages`:
 * verifying the package, then the schema and settings, folders, assets,
 * and records.
 */
export function restoreStage(job: RestoreJob): string {
  if (job.state === 'checking' || job.state === 'checked') return 'verify'

  const stage = job.report.stage ?? 'project'

  return ['project', 'folders', 'assets', 'records'].includes(stage) ? stage : 'finish'
}

/** Progress in whole percent; null before the restore knows how much there is. */
export function restorePercent(job: RestoreJob): number | null {
  const { processed, total } = job.progress

  if (total === 0) return null

  return Math.min(100, Math.floor((processed / total) * 100))
}

/** Whether the package being restored seals people or secrets, which need its password. */
export function restoreSealed(job: RestoreJob): boolean {
  const contains = job.report.package?.contains ?? {}

  return contains.users === true || contains.secrets === true
}

/** The packages an installation can start from. */
export function installable(packages: readonly InstallPackage[]): InstallPackage[] {
  return packages.filter((item) => item.refusal === null && item.package !== null)
}

/** When a package was made, in the interface's language. */
export function packageDate(createdAt: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(
    new Date(createdAt),
  )
}
