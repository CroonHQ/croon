import { describe, expect, it } from 'vitest'
import {
  installable,
  packageDate,
  restorePercent,
  restoreSealed,
  restoreStage,
  restoreStep,
} from './restore'
import type { InstallPackage, RestoreJob } from './types'

function job(changes: Partial<RestoreJob> = {}): RestoreJob {
  return {
    id: '019a8b7c-0000-7000-8000-000000000001',
    state: 'checking',
    input: { file: 'package-20261122-100000-abcdef.zip' },
    progress: { processed: 0, total: 0 },
    report: {},
    error: null,
    ...changes,
  }
}

describe('restoreStep', () => {
  it('runs a restore that runs without an error, and retries one with an error', () => {
    expect(restoreStep(job(), false)).toBe('run')
    expect(restoreStep(job({ state: 'converting' }), false)).toBe('run')
    expect(restoreStep(job({ state: 'converting', error: 'converting' }), false)).toBe('retry')
  })

  it('confirms a verified package', () => {
    expect(restoreStep(job({ state: 'checked' }), false)).toBe('confirm')
  })

  it('offers another package when the restore failed for good or none started', () => {
    expect(restoreStep(job({ state: 'failed', error: 'package_damaged' }), false)).toBe('choose')
    expect(restoreStep(job({ state: 'cancelled' }), false)).toBe('choose')
    expect(restoreStep(null, false)).toBe('choose')
  })

  it('is done once installed', () => {
    expect(restoreStep(job({ state: 'done' }), false)).toBe('done')
    expect(restoreStep(null, true)).toBe('done')
  })
})

describe('restoreStage', () => {
  it('verifies the package before restoring it part by part', () => {
    expect(restoreStage(job())).toBe('verify')
    expect(restoreStage(job({ state: 'checked' }))).toBe('verify')
    expect(restoreStage(job({ state: 'converting', report: { stage: 'assets' } }))).toBe('assets')
    expect(restoreStage(job({ state: 'converting', report: { stage: 'done' } }))).toBe('finish')
  })
})

describe('restorePercent', () => {
  it('is unknown before the restore knows how much there is', () => {
    expect(restorePercent(job())).toBeNull()
    expect(restorePercent(job({ progress: { processed: 1, total: 3 } }))).toBe(33)
    expect(restorePercent(job({ progress: { processed: 5, total: 3 } }))).toBe(100)
  })
})

describe('restoreSealed', () => {
  it('tells whether the package seals people or secrets', () => {
    const origin = { name: 'Revista' }

    expect(restoreSealed(job())).toBe(false)
    expect(restoreSealed(job({ report: { package: { contains: { users: true }, origin } } }))).toBe(
      true,
    )
    expect(
      restoreSealed(job({ report: { package: { contains: { secrets: true }, origin } } })),
    ).toBe(true)
    expect(
      restoreSealed(job({ report: { package: { contains: { content: true }, origin } } })),
    ).toBe(false)
  })
})

describe('installable', () => {
  it('keeps the packages an installation can start from', () => {
    const readable: InstallPackage = {
      file: 'revista.zip',
      bytes: 1024,
      package: {
        packageId: '019a9c4e-5f1a-7b3c-9d2e-4f6a8b0c1d2e',
        type: 'complete',
        createdAt: '2026-11-22T10:00:00Z',
        croonVersion: '0.2.4',
        origin: { installationId: 'x', name: 'Revista', environment: 'production' },
        contains: { project: true, content: true },
        counts: { records: 3 },
        sealed: false,
        release: null,
        requirements: { php: '8.3.0', extensions: ['dom'] },
      },
      refusal: null,
    }
    const refused: InstallPackage = {
      ...readable,
      file: 'structure.zip',
      refusal: { reason: 'not_complete', details: {} },
    }
    const unreadable: InstallPackage = {
      file: 'notes.zip',
      bytes: 9,
      package: null,
      refusal: { reason: 'package_invalid', details: {} },
    }

    expect(installable([refused, readable, unreadable])).toEqual([readable])
  })
})

describe('packageDate', () => {
  it('shows when a package was made in the interface language', () => {
    expect(packageDate('2026-11-22T10:00:00Z', 'en')).toMatch(/Nov 22, 2026/)
  })
})
