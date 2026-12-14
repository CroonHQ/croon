import { describe, expect, it, vi } from 'vitest'
import type { Field, Model } from '../schema/types'
import { batches, publishInBatches, publishProblems, tally, type PublishResult } from './pending'

const field = (apiKey: string, label: string): Field =>
  ({ id: `f_${apiKey}`, apiKey, label }) as Field
const model = { id: 'm_news', fields: [field('title', 'Title'), field('body', 'Body')] } as Model
const ids = (count: number): string[] => Array.from({ length: count }, (_, index) => `r${index}`)
const published = (batch: string[]): PublishResult[] =>
  batch.map((id) => ({ id, status: 'published' }))

describe('batches', () => {
  it('splits a list into consecutive groups of at most the size', () => {
    expect(batches(ids(5), 2)).toEqual([['r0', 'r1'], ['r2', 'r3'], ['r4']])
    expect(batches(ids(4), 2)).toEqual([
      ['r0', 'r1'],
      ['r2', 'r3'],
    ])
    expect(batches([], 2)).toEqual([])
  })
})

describe('publishInBatches', () => {
  it('sends one batch after another and reports progress', async () => {
    const publish = vi.fn(async (batch: string[]) => published(batch))
    const progress = vi.fn()

    const { results, failed } = await publishInBatches(ids(5), publish, progress, 2)

    expect(failed).toBe(false)
    expect(results.map((result) => result.id)).toEqual(ids(5))
    expect(publish.mock.calls.map(([batch]) => batch)).toEqual([['r0', 'r1'], ['r2', 'r3'], ['r4']])
    expect(progress.mock.calls).toEqual([
      [0, 5],
      [2, 5],
      [4, 5],
      [5, 5],
    ])
  })

  it('stops at a batch that fails, keeping the results before it', async () => {
    const publish = vi.fn(async (batch: string[]) => {
      if (batch.includes('r2')) throw new Error('offline')

      return published(batch)
    })

    const { results, failed } = await publishInBatches(ids(6), publish, undefined, 2)

    expect(failed).toBe(true)
    expect(results.map((result) => result.id)).toEqual(['r0', 'r1'])
    expect(publish).toHaveBeenCalledTimes(2)
  })

  it('sends nothing without records', async () => {
    const publish = vi.fn(async (batch: string[]) => published(batch))

    expect(await publishInBatches([], publish)).toEqual({ results: [], failed: false })
    expect(publish).not.toHaveBeenCalled()
  })
})

describe('tally', () => {
  it('counts what was published, what needs fixes, and what was skipped', () => {
    expect(
      tally([
        { id: 'a', status: 'published' },
        { id: 'b', status: 'invalid', errors: { title: 'required' } },
        { id: 'c', status: 'not_found' },
        { id: 'd', status: 'published' },
        { id: 'e', status: 'converting' },
      ]),
    ).toEqual({ published: 2, invalid: 1, skipped: 2 })
  })
})

describe('publishProblems', () => {
  it('names the fields to complete in the model order and the languages to add', () => {
    expect(
      publishProblems(
        {
          'body.0.link': 'invalid_reference',
          'title.en': 'required',
          'title.ca': 'required',
          'locales.es': 'required',
        },
        model,
      ),
    ).toEqual({ fields: ['Title', 'Body'], locales: ['es'] })
  })

  it('keeps the API name of a field the model no longer has', () => {
    expect(publishProblems({ gallery: 'too_few' }, model)).toEqual({
      fields: ['gallery'],
      locales: [],
    })
    expect(publishProblems({ title: 'required' }, undefined)).toEqual({
      fields: ['title'],
      locales: [],
    })
  })
})
