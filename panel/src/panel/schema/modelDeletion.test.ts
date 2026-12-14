import { describe, expect, it } from 'vitest'
import { ApiError } from '../../shared/api'
import { refusedForRecords, unfinishedDeletions } from './modelDeletion'

describe('refusedForRecords', () => {
  it('tells a refusal for records from other refusals', () => {
    expect(refusedForRecords(new ApiError(422, { id: 'has_records' }))).toBe(true)
    expect(refusedForRecords(new ApiError(422, { id: 'in_use' }))).toBe(false)
    expect(refusedForRecords(new ApiError(409, {}, 'changes_pending'))).toBe(false)
    expect(refusedForRecords(new Error('offline'))).toBe(false)
  })
})

describe('unfinishedDeletions', () => {
  it('keeps deletions with records that have not ended, of no other kind', () => {
    const job = (kind: string, state: string) => ({ id: `${kind}-${state}`, kind, state })

    expect(
      unfinishedDeletions([
        job('models.delete', 'converting'),
        job('models.delete', 'done'),
        job('fields.convert', 'converting'),
      ]).map((found) => found.id),
    ).toEqual(['models.delete-converting'])
  })
})
