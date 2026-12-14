import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../shared/api'
import { bulkActions, runPerRecord } from './bulkActions'

const everything = { publish: true, create: true, delete: true }

describe('bulkActions', () => {
  it('offers nothing without records', () => {
    expect(bulkActions([], everything)).toEqual([])
  })

  it('offers only what applies to every record', () => {
    expect(bulkActions([{ status: 'draft' }], everything)).toEqual([
      'publish',
      'duplicate',
      'delete',
    ])
    expect(bulkActions([{ status: 'published' }], everything)).toEqual([
      'unpublish',
      'duplicate',
      'delete',
    ])
    expect(bulkActions([{ status: 'changed' }], everything)).toEqual([
      'publish',
      'unpublish',
      'duplicate',
      'delete',
    ])
    expect(bulkActions([{ status: 'draft' }, { status: 'published' }], everything)).toEqual([
      'duplicate',
      'delete',
    ])
  })

  it('leaves out what the role does not allow', () => {
    const records = [{ status: 'changed' as const }]
    const nothing = { publish: false, create: false, delete: false }

    expect(bulkActions(records, { ...nothing, delete: true })).toEqual(['delete'])
    expect(bulkActions(records, { ...nothing, create: true })).toEqual(['duplicate'])
    expect(bulkActions(records, { ...nothing, publish: true })).toEqual(['publish', 'unpublish'])
    expect(bulkActions(records, nothing)).toEqual([])
  })
})

describe('runPerRecord', () => {
  it('runs one record after another and reports progress', async () => {
    const run = vi.fn(async () => undefined)
    const progress = vi.fn()

    const result = await runPerRecord(['a', 'b'], run, progress)

    expect(result).toEqual({
      done: ['a', 'b'],
      invalid: [],
      skipped: [],
      locked: [],
      failed: false,
    })
    expect(run.mock.calls).toEqual([['a'], ['b']])
    expect(progress.mock.calls).toEqual([
      [0, 2],
      [1, 2],
      [2, 2],
    ])
  })

  it.each([403, 404, 409])('skips a record the server refuses with %i', async (status) => {
    const run = vi.fn(async (id: string) => {
      if (id === 'b') throw new ApiError(status)
    })

    await expect(runPerRecord(['a', 'b', 'c'], run)).resolves.toEqual({
      done: ['a', 'c'],
      invalid: [],
      skipped: ['b'],
      locked: [],
      failed: false,
    })
  })

  it('leaves alone a record someone else is editing, and tells it apart', async () => {
    const run = vi.fn(async (id: string) => {
      if (id === 'b') throw new ApiError(409, {}, 'locked', { holder: { id: 'u', name: 'Inès' } })
    })

    await expect(runPerRecord(['a', 'b', 'c'], run)).resolves.toEqual({
      done: ['a', 'c'],
      invalid: [],
      skipped: [],
      locked: ['b'],
      failed: false,
    })
  })

  it('goes on past a record that lacks what the action needs', async () => {
    const run = vi.fn(async (id: string) => {
      if (id === 'b') throw new ApiError(422, { title: 'required' })
    })
    const progress = vi.fn()

    await expect(runPerRecord(['a', 'b', 'c'], run, progress)).resolves.toEqual({
      done: ['a', 'c'],
      invalid: ['b'],
      skipped: [],
      locked: [],
      failed: false,
    })
    expect(progress).toHaveBeenLastCalledWith(3, 3)
  })

  it.each([
    ['a server error', new ApiError(500)],
    ['a lost connection', new TypeError('Failed to fetch')],
  ])('stops at %s and keeps what was done', async (_name, error) => {
    const run = vi.fn(async (id: string) => {
      if (id === 'b') throw error
    })

    await expect(runPerRecord(['a', 'b', 'c'], run)).resolves.toEqual({
      done: ['a'],
      invalid: [],
      skipped: [],
      locked: [],
      failed: true,
    })
    expect(run).toHaveBeenCalledTimes(2)
  })
})
