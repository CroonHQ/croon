import { describe, expect, it, vi } from 'vitest'
import { BATCH_SIZE, inBatches } from './batches'

const ids = (count: number) => Array.from({ length: count }, (_, index) => `id-${index}`)

describe('inBatches', () => {
  it('reads up to one batch in a single request', async () => {
    const read = vi.fn((batch: string[]) => Promise.resolve(batch.length))

    expect(await inBatches(ids(BATCH_SIZE), read)).toEqual([100])
    expect(read).toHaveBeenCalledOnce()
  })

  it('splits more IDs into batches of at most 100, in order', async () => {
    const read = vi.fn((batch: string[]) => Promise.resolve(batch))

    const batches = await inBatches(ids(BATCH_SIZE + 1), read)

    expect(batches.map((batch) => batch.length)).toEqual([100, 1])
    expect(batches.flat()).toEqual(ids(BATCH_SIZE + 1))
  })

  it('reads nothing for no IDs', async () => {
    const read = vi.fn()

    expect(await inBatches([], read)).toEqual([])
    expect(read).not.toHaveBeenCalled()
  })

  it('rejects when a batch fails', async () => {
    await expect(
      inBatches(ids(150), (batch) =>
        batch.length < BATCH_SIZE ? Promise.reject(new Error('refused')) : Promise.resolve(batch),
      ),
    ).rejects.toThrow('refused')
  })
})
