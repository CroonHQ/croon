import { describe, expect, it } from 'vitest'
import {
  downloadUrl,
  needsCheck,
  progressPercent,
  reasonLabel,
  runBackupJob,
  stageOf,
  statusOf,
  type BackupJob,
  type BackupReason,
} from './backups'

function job(overrides: Partial<BackupJob> = {}): BackupJob {
  return {
    id: 'job-1',
    kind: 'backups.create',
    state: 'converting',
    progress: { processed: 0, total: 0 },
    report: { file: 'backup-20261116-120000-abcdef.zip', stage: 'database' },
    error: null,
    ...overrides,
  }
}

describe('progressPercent', () => {
  it('is unknown while the database is copied, and whole percents after', () => {
    expect(progressPercent(job())).toBeNull()
    expect(progressPercent(job({ progress: { processed: 1, total: 3 } }))).toBe(33)
    expect(progressPercent(job({ state: 'done' }))).toBe(100)
  })
})

describe('reasonLabel', () => {
  it('says a backup was made by hand, or before applying how many schema changes', () => {
    expect(reasonLabel({ kind: 'manual' })).toEqual({ key: 'manual', count: 1 })
    expect(reasonLabel({ kind: 'schema', changes: 6 })).toEqual({ key: 'schema', count: 6 })
    expect(reasonLabel({ kind: 'schema', changes: 0 })).toEqual({ key: 'schema', count: 0 })
  })

  it('says a backup was made before restoring another', () => {
    expect(reasonLabel({ kind: 'restore' })).toEqual({ key: 'restore', count: 1 })
  })

  it('says nothing for a backup made before reasons were kept, or of a kind it does not know', () => {
    expect(reasonLabel(null)).toBeNull()
    expect(reasonLabel({ kind: 'unheard' } as unknown as BackupReason)).toBeNull()
  })
})

describe('stageOf', () => {
  it('names what a backup or a verification does now', () => {
    expect(stageOf(job())).toBe('database')
    expect(stageOf(job({ report: { file: 'x', stage: 'files' } }))).toBe('files')
    expect(stageOf(job({ report: { file: 'x', stage: 'finish' } }))).toBe('finish')
    expect(stageOf(job({ state: 'done', report: { file: 'x', stage: 'done' } }))).toBe('finish')
    expect(stageOf(job({ kind: 'backups.verify', report: { file: 'x' } }))).toBe('verify')
  })
})

describe('stageOf, of a restore', () => {
  const restore = (stage: BackupJob['report']['stage']): BackupJob =>
    job({ kind: 'backups.restore', report: { file: 'x', stage } })

  it('names each step, also when it makes and checks the backup before', () => {
    expect(
      (['extract', 'database', 'safety', 'check', 'swap', 'done'] as const).map((stage) =>
        stageOf(restore(stage)),
      ),
    ).toEqual(['extract', 'prepare', 'safety', 'verify', 'swap', 'swap'])
  })
})

describe('needsCheck', () => {
  it('checks a backup made by hand once it is done, never one applying changes made', () => {
    const manual = { reason: { kind: 'manual' as const } }

    expect(needsCheck(job({ state: 'done', input: manual }))).toBe(true)
    expect(needsCheck(job({ input: manual }))).toBe(false)
    expect(
      needsCheck(job({ state: 'done', input: { reason: { kind: 'schema', changes: 2 } } })),
    ).toBe(false)
    expect(needsCheck(job({ kind: 'backups.verify', state: 'done' }))).toBe(false)
  })
})

describe('statusOf', () => {
  it('says whether the last check found the backup intact, or that there was none', () => {
    const at = '2026-12-12T20:09:08Z'

    expect(statusOf({ verification: { at, valid: true } })).toBe('intact')
    expect(statusOf({ verification: { at, valid: false } })).toBe('damaged')
    expect(statusOf({ verification: null })).toBe('unchecked')
  })
})

describe('downloadUrl', () => {
  it('points at the authenticated download', () => {
    expect(downloadUrl('backup-20261116-120000-abcdef.zip')).toBe(
      '/api/admin/backups/backup-20261116-120000-abcdef.zip',
    )
  })
})

describe('runBackupJob', () => {
  it('runs until the job ends, reporting each batch', async () => {
    const seen: number[] = []
    let processed = 0
    const last = await runBackupJob(
      job(),
      async () => {
        processed++
        return job({
          state: processed === 3 ? 'done' : 'converting',
          progress: { processed, total: 3 },
        })
      },
      (current) => seen.push(current.progress.processed),
      () => false,
    )

    expect(last.state).toBe('done')
    expect(seen).toEqual([1, 2, 3])
  })

  it('stops at an error, and pauses when told to', async () => {
    const failed = await runBackupJob(
      job(),
      async () => job({ error: 'write_failed' }),
      () => {},
      () => false,
    )
    let runs = 0
    const paused = await runBackupJob(
      job(),
      async () => {
        runs++
        return job()
      },
      () => {},
      () => runs >= 2,
    )

    expect(failed.error).toBe('write_failed')
    expect(runs).toBe(2)
    expect(paused.state).toBe('converting')
  })
})
