import { ApiError, operation } from '../../shared/api'
import { isActive, runJob, type RunnableJob } from './conversion'

/**
 * Deleting a model with its records (`models.delete` with
 * `deleteRecords`): a job the panel runs until the records are gone and
 * the model is removed.
 */
export interface ModelDeletionJob extends RunnableJob {
  kind: 'models.delete'
  subject: string
  report: {
    model: { id: string; apiKey: string; label: string }
    deleted: number
  }
}

/**
 * Whether deleting was refused because the model has records, which only
 * deleting them with it can do.
 */
export function refusedForRecords(error: unknown): boolean {
  return error instanceof ApiError && error.errors.id === 'has_records'
}

/** The deletions with records that have not ended, among jobs of any kind. */
export function unfinishedDeletions(jobs: readonly { kind: string }[]): ModelDeletionJob[] {
  return jobs.filter(
    (job): job is ModelDeletionJob =>
      job.kind === 'models.delete' && isActive(job as ModelDeletionJob),
  )
}

/**
 * Runs a deletion with its records to the end, or until it stops on an
 * error, reporting each batch; resolves to the last job seen.
 */
export async function finishDeletion(
  job: ModelDeletionJob,
  progress: (job: ModelDeletionJob) => void,
): Promise<ModelDeletionJob> {
  return runJob(
    job,
    async (id) => (await operation<{ job: ModelDeletionJob }>('jobs.run', { id })).job,
    progress,
  )
}
