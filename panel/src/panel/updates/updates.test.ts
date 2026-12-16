import { describe, expect, it, vi } from 'vitest'
import {
  failedRequirements,
  offeredReleases,
  progressPercent,
  runUpdateJob,
  updatesLock,
  installedInRepository,
  RETRIED_ERROR,
  type AvailableRelease,
  type UpdateJob,
} from './updates'

function job(
  overrides: Partial<UpdateJob> = {},
  stage: UpdateJob['report']['stage'] = 'download',
): UpdateJob {
  return {
    id: 'job',
    kind: 'updates.install',
    state: 'checking',
    input: { version: '1.1.0', source: 'feed' },
    progress: { processed: 0, total: 0 },
    report: {
      stage,
      from: '1.0.0',
      release: {
        version: '1.1.0',
        released: '2026-11-17',
        php: '8.3.0',
        extensions: ['dom'],
        notes: null,
        archiveBytes: 100,
        unpackedBytes: 300,
        files: 3,
      },
    },
    error: null,
    ...overrides,
  }
}

describe('offeredReleases', () => {
  const release = (version: string): AvailableRelease => ({
    ...job().report.release,
    version,
    requirements: [],
  })
  const next = (pro: string | null, error: string | null) => ({
    ...release('2.0.0'),
    pro: { version: pro, error },
  })

  it('offers a newer major only with the Pro the license offers for it', () => {
    expect(offeredReleases(null)).toEqual([])
    expect(offeredReleases({ available: release('1.2.0'), next: null })).toMatchObject([
      { release: { version: '1.2.0' }, pro: null },
    ])
    expect(offeredReleases({ available: null, next: next(null, 'no_license') })).toEqual([])
    expect(
      offeredReleases({ available: release('1.2.0'), next: next('2.1.0', null) }),
    ).toMatchObject([
      { release: { version: '1.2.0' }, pro: null },
      { release: { version: '2.0.0' }, pro: '2.1.0' },
    ])
  })
})

describe('progressPercent', () => {
  it('measures the download and the file checks', () => {
    expect(progressPercent(job({ progress: { processed: 25, total: 100 } }))).toBe(25)
    expect(progressPercent(job({ progress: { processed: 3, total: 4 } }, 'extract'))).toBe(75)
    expect(progressPercent(job({ progress: { processed: 0, total: 0 } }))).toBe(0)
  })

  it('has no measure for steps of one request', () => {
    expect(progressPercent(job({ progress: { processed: 0, total: 1 } }, 'swap'))).toBeNull()
    expect(progressPercent(job({}, 'verify'))).toBeNull()
  })
})

describe('failedRequirements', () => {
  it('lists required checks that failed', () => {
    expect(
      failedRequirements([
        { id: 'php', passed: true, required: true, value: '8.3.1' },
        { id: 'zip', passed: false, required: true, value: '' },
        { id: 'other', passed: false, required: false, value: '' },
      ]).map(({ id }) => id),
    ).toEqual(['zip'])
  })
})

describe('runUpdateJob', () => {
  it('runs batches until the job waits for confirmation', async () => {
    const answers = [
      job({ progress: { processed: 50, total: 100 } }),
      job({ state: 'checked' }, 'ready'),
    ]
    const run = vi.fn(async () => answers.shift() ?? job({ state: 'failed' }))
    const seen: UpdateJob[] = []

    const last = await runUpdateJob(
      job(),
      run,
      (current) => seen.push(current),
      () => false,
    )

    expect(last.state).toBe('checked')
    expect(run).toHaveBeenCalledTimes(2)
    expect(seen).toHaveLength(2)
  })

  it('tries again while the server still runs the replaced code', async () => {
    const answers = [
      job({ state: 'converting', error: RETRIED_ERROR }, 'migrate'),
      job({ state: 'done' }, 'done'),
    ]
    const wait = vi.fn(async () => undefined)

    const last = await runUpdateJob(
      job({ state: 'converting' }, 'swap'),
      async () => answers.shift() ?? job({ state: 'failed' }),
      () => undefined,
      () => false,
      { wait },
    )

    expect(last.state).toBe('done')
    expect(wait).toHaveBeenCalledTimes(1)
  })

  it('stops at other errors and when the page closes', async () => {
    const failing = vi.fn(async () => job({ error: 'download_failed' }))

    expect(
      (
        await runUpdateJob(
          job(),
          failing,
          () => undefined,
          () => false,
        )
      ).error,
    ).toBe('download_failed')
    expect(failing).toHaveBeenCalledTimes(1)

    const never = vi.fn(async () => job())

    await runUpdateJob(
      job(),
      never,
      () => undefined,
      () => true,
    )

    expect(never).not.toHaveBeenCalled()
  })
})

describe('updatesLock', () => {
  it('says when the panel cannot install updates', () => {
    expect(updatesLock({ mode: 'builtin' })).toBeNull()
    expect(updatesLock({ mode: 'deployment' })).toBe('deployment')
  })
})

describe('installedInRepository', () => {
  const rollback = { from: '1.2.0', to: '1.2.1' }

  it('names the version an update put in a Git repository', () => {
    expect(installedInRepository({ mode: 'builtin', repository: true, rollback })).toBe('1.2.1')
  })

  it('says nothing without a repository, an update, or where the deployment carries the code', () => {
    expect(installedInRepository({ mode: 'builtin', repository: false, rollback })).toBeNull()
    expect(installedInRepository({ mode: 'builtin', repository: true, rollback: null })).toBeNull()
    expect(installedInRepository({ mode: 'deployment', repository: true, rollback })).toBeNull()
  })
})
