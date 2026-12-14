import { beforeEach, describe, expect, it, vi } from 'vitest'
import { initialDataMessage, modelRecordIds, setInitialData } from './initialData'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation,
}))

const { ApiError } = await import('../../shared/api')

const records = (from: number, count: number) =>
  Array.from({ length: count }, (_, index) => ({ id: `r-${from + index}` }))

beforeEach(() => {
  operation.mockReset()
})

describe('modelRecordIds', () => {
  it('reads every page of the model', async () => {
    operation
      .mockResolvedValueOnce({ records: records(0, 100), total: 150 })
      .mockResolvedValueOnce({ records: records(100, 50), total: 150 })

    const ids = await modelRecordIds('m-1')

    expect(ids).toHaveLength(150)
    expect(ids.at(-1)).toBe('r-149')
    expect(operation).toHaveBeenLastCalledWith('records.list', {
      modelId: 'm-1',
      limit: 100,
      offset: 100,
    })
  })

  it('stops at an empty model', async () => {
    operation.mockResolvedValueOnce({ records: [], total: 0 })

    expect(await modelRecordIds('m-1')).toEqual([])
    expect(operation).toHaveBeenCalledOnce()
  })
})

describe('setInitialData', () => {
  it('marks or unmarks each record', async () => {
    operation.mockResolvedValue({})

    const marked = await setInitialData(['a', 'b'], true)
    expect(marked.done).toEqual(['a', 'b'])
    expect(operation).toHaveBeenCalledWith('seeders.mark', { recordId: 'a' })

    await setInitialData(['a'], false)
    expect(operation).toHaveBeenLastCalledWith('seeders.unmark', { recordId: 'a' })
  })

  it('skips a record refused alone and goes on', async () => {
    operation.mockRejectedValueOnce(new ApiError(404)).mockResolvedValueOnce({})

    const result = await setInitialData(['gone', 'b'], true)

    expect(result).toMatchObject({ done: ['b'], skipped: ['gone'], failed: false })
  })

  it('stops when the structure refuses every record alike', async () => {
    operation.mockRejectedValueOnce(new ApiError(409, {}, 'changes_pending'))

    const result = await setInitialData(['a', 'b'], true)

    expect(result).toMatchObject({
      done: [],
      skipped: [],
      locked: [],
      failed: true,
      stoppedBy: 'changes_pending',
    })
    expect(operation).toHaveBeenCalledOnce()
  })
})

describe('initialDataMessage', () => {
  const run = (overrides: Partial<Parameters<typeof initialDataMessage>[0]> = {}) => ({
    done: ['a', 'b'],
    invalid: [],
    skipped: [],
    locked: [],
    failed: false,
    stoppedBy: null,
    ...overrides,
  })

  it('counts what was marked, and what was refused or skipped', () => {
    expect(initialDataMessage(run(), true)).toEqual({
      keys: [['panel.records.initialData.markedCount', 2]],
      reason: null,
      stopped: false,
      tone: 'success',
    })
    expect(initialDataMessage(run({ invalid: ['c'], skipped: ['d'] }), false)).toMatchObject({
      keys: [
        ['panel.records.initialData.unmarkedCount', 2],
        ['panel.pending.refusedCount', 1],
        ['panel.pending.skippedCount', 1],
      ],
      tone: 'warning',
    })
    expect(initialDataMessage(run({ done: [], skipped: ['a'] }), true).tone).toBe('error')
  })

  it('says how far a stopped run got, and why', () => {
    expect(
      initialDataMessage(run({ done: ['a'], failed: true, stoppedBy: 'schema_locked' }), true),
    ).toEqual({
      keys: [['panel.records.initialData.markedStopped', 1]],
      reason: 'schema_locked',
      stopped: true,
      tone: 'warning',
    })
    expect(initialDataMessage(run({ done: [], failed: true }), true).tone).toBe('error')
  })
})
