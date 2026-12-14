import { describe, expect, it } from 'vitest'
import { ApiError } from '../../shared/api'
import { recordConflict, recordHolder } from './recordConflict'

describe('recordConflict', () => {
  it('reads who changed the record since, and its version now', () => {
    const error = new ApiError(409, {}, 'changed', {
      version: 4,
      updatedAt: '2026-12-09T10:42:00Z',
      updatedBy: { type: 'user', name: 'Inès' },
    })

    expect(recordConflict(error)).toEqual({
      version: 4,
      updatedAt: '2026-12-09T10:42:00Z',
      updatedBy: { type: 'user', name: 'Inès' },
    })
  })

  it('keeps a conflict whose author is unknown, and leaves other refusals out', () => {
    expect(
      recordConflict(
        new ApiError(409, {}, 'changed', {
          version: 2,
          updatedAt: '2026-12-09T10:42:00Z',
          updatedBy: null,
        }),
      )?.updatedBy,
    ).toBeNull()
    expect(recordConflict(new ApiError(409, {}, 'converting'))).toBeNull()
    expect(recordConflict(new Error('offline'))).toBeNull()
  })
})

describe('recordHolder', () => {
  it('names who is editing a record that was refused as locked', () => {
    expect(
      recordHolder(new ApiError(409, {}, 'locked', { holder: { id: 'u1', name: 'Inès' } })),
    ).toBe('Inès')
    expect(recordHolder(new ApiError(409, {}, 'changed'))).toBeNull()
  })
})
