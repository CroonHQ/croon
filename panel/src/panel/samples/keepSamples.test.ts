import { describe, expect, it, vi } from 'vitest'
import { allSamples, keepInBatches, type KeepResult } from './keepSamples'

describe('allSamples', () => {
  it('needs every record to be a sample, and one at least', () => {
    expect(allSamples([])).toBe(false)
    expect(allSamples([{ sample: true }, { sample: false }])).toBe(false)
    expect(allSamples([{ sample: true }, { sample: true }])).toBe(true)
  })
})

describe('keepInBatches', () => {
  const kept = (batch: string[]): Promise<KeepResult[]> =>
    Promise.resolve(batch.map((id) => ({ id, status: 'kept' as const })))

  it('sends 25 records at a time and reports the progress', async () => {
    const ids = Array.from({ length: 30 }, (_, index) => `r${index}`)
    const keep = vi.fn(kept)
    const progress = vi.fn()

    expect(await keepInBatches(ids, keep, progress)).toEqual({
      done: ids,
      invalid: [],
      skipped: [],
      locked: [],
      failed: false,
    })
    expect(keep.mock.calls.map(([batch]) => batch.length)).toEqual([25, 5])
    expect(progress.mock.calls).toEqual([
      [0, 30],
      [25, 30],
      [30, 30],
    ])
  })

  it('counts what is no longer a sample as done, and the rest refused as skipped', async () => {
    const keep = (): Promise<KeepResult[]> =>
      Promise.resolve([
        { id: 'a', status: 'kept' },
        { id: 'b', status: 'not_sample' },
        { id: 'c', status: 'not_found' },
        { id: 'd', status: 'converting' },
      ])

    expect(await keepInBatches(['a', 'b', 'c', 'd'], keep)).toEqual({
      done: ['a', 'b'],
      invalid: [],
      locked: [],
      skipped: ['c', 'd'],
      failed: false,
    })
  })

  it('stops at a batch that fails, keeping what was done', async () => {
    const ids = Array.from({ length: 30 }, (_, index) => `r${index}`)
    const keep = vi.fn(kept).mockImplementationOnce(kept).mockRejectedValueOnce(new Error('down'))

    const run = await keepInBatches(ids, keep)

    expect(run.failed).toBe(true)
    expect(run.done).toHaveLength(25)
  })
})
