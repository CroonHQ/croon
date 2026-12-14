import { describe, expect, it } from 'vitest'
import { needsDailyCheck, schemaChangesBadge, updatesBadge } from './navBadges'
import type { ProStatus, UpdateCheck } from './updates/updates'

describe('schemaChangesBadge', () => {
  it('shows nothing without a status or while the database matches the files', () => {
    expect(schemaChangesBadge(null, null)).toBeNull()
    expect(schemaChangesBadge({ valid: true, inSync: true }, 0)).toBeNull()
  })

  it('counts the pending changes', () => {
    expect(schemaChangesBadge({ valid: true, inSync: false }, 6)).toEqual({
      text: '6',
      tone: 'accent',
      label: { key: 'pendingChanges', values: { n: 6 } },
    })
  })

  it('counts pending seeders while the files are in sync', () => {
    expect(schemaChangesBadge({ valid: true, inSync: true }, 2)?.text).toBe('2')
  })

  it('marks changes it cannot count, and invalid files as an error', () => {
    expect(schemaChangesBadge({ valid: true, inSync: false }, 0)?.text).toBe('!')
    expect(schemaChangesBadge({ valid: true, inSync: false }, null)?.label.key).toBe(
      'unlistedChanges',
    )
    expect(schemaChangesBadge({ valid: false, inSync: false }, null)).toMatchObject({
      text: '!',
      tone: 'danger',
    })
  })
})

describe('updatesBadge', () => {
  const check = (version: string | null): UpdateCheck => ({
    checkedAt: '2026-11-21T10:00:00Z',
    error: null,
    latest: version,
    heldBack: null,
    available: version
      ? {
          version,
          released: '2026-11-21',
          php: '8.3',
          extensions: [],
          notes: null,
          archiveBytes: 1,
          unpackedBytes: 1,
          files: 1,
          requirements: [],
        }
      : null,
    next: null,
  })

  it('shows the newer version the last check found', () => {
    expect(
      updatesBadge({ check: check('0.3.0'), maintenance: null, pro: null, proUpdate: null }),
    ).toMatchObject({
      text: '0.3.0',
      tone: 'accent',
    })
  })

  it('shows nothing without a newer version or a check', () => {
    expect(updatesBadge(null)).toBeNull()
    expect(updatesBadge({ check: null, maintenance: null, pro: null, proUpdate: null })).toBeNull()
    expect(
      updatesBadge({ check: check(null), maintenance: null, pro: null, proUpdate: null }),
    ).toBeNull()
  })

  it('shows a newer Pro once there is no newer Croon', () => {
    const pro = { maintenance: null, pro: null, proUpdate: '1.3.0' }

    expect(updatesBadge({ ...pro, check: check(null) })).toEqual({
      text: 'Pro',
      tone: 'accent',
      label: { key: 'proUpdateAvailable', values: { version: '1.3.0' } },
    })
    expect(updatesBadge({ ...pro, check: check('0.3.0') })?.text).toBe('0.3.0')
  })

  it('marks Pro installed but not loaded as an error, before a newer version', () => {
    const pro: ProStatus = {
      loaded: false,
      version: '1.2.0',
      reason: 'file_modified',
      extensions: [],
    }

    expect(
      updatesBadge({ check: check('0.3.0'), maintenance: null, pro, proUpdate: '1.3.0' }),
    ).toMatchObject({
      text: '!',
      tone: 'danger',
      label: { key: 'proNotLoaded' },
    })
    expect(
      updatesBadge({
        check: null,
        maintenance: null,
        pro: { ...pro, loaded: true, reason: null },
        proUpdate: null,
      }),
    ).toBeNull()
  })

  it('marks an extension Pro left out as an error, before a newer version', () => {
    const pro: ProStatus = {
      loaded: true,
      version: '1.2.0',
      reason: null,
      extensions: [
        { name: 'acme', version: '1.0.0', loaded: true, reason: null },
        { name: 'old', version: '0.1.0', loaded: false, reason: 'contract_mismatch' },
      ],
    }

    expect(
      updatesBadge({ check: check('0.3.0'), maintenance: null, pro, proUpdate: '1.3.0' }),
    ).toMatchObject({
      text: '!',
      tone: 'danger',
      label: { key: 'extensionNotLoaded' },
    })
  })

  it('marks an update stopped halfway as an error first', () => {
    expect(
      updatesBadge({
        check: check('0.3.0'),
        maintenance: 'rollback_failed',
        pro: null,
        proUpdate: null,
      }),
    ).toMatchObject({
      text: '!',
      tone: 'danger',
    })
  })
})

describe('needsDailyCheck', () => {
  const idle = { check: null, outbound: true, job: null, maintenance: null } as const

  it('checks when no check ran in the last day', () => {
    expect(needsDailyCheck(idle)).toBe(true)
  })

  it('does not check again, offline, or during an update', () => {
    expect(
      needsDailyCheck({
        ...idle,
        check: {
          checkedAt: '2026-11-21T10:00:00Z',
          error: null,
          latest: null,
          available: null,
          heldBack: null,
          next: null,
        },
      }),
    ).toBe(false)
    expect(needsDailyCheck({ ...idle, outbound: false })).toBe(false)
    expect(needsDailyCheck({ ...idle, maintenance: 'update' })).toBe(false)
  })
})
