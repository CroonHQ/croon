import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../shared/api'
import type { Model } from '../schema/types'
import {
  canRemoveExample,
  convertSamples,
  createdCounts,
  editedSamples,
  exampleBlockers,
  EVERY_MODEL,
  exampleNeedsName,
  generatableModels,
  generateInput,
  generateSamples,
  generateTargets,
  hasUnpublishedSamples,
  listLabels,
  normalizeCount,
  publishedSamples,
  removeExample,
  removeSamples,
  sampleProblem,
  sampleRows,
  shouldWarnAboutSamples,
  singletonFilled,
  totalSamples,
  unfilledLines,
  type ExampleDeletion,
  type ExampleStatus,
  type SampleConversion,
  type SampleDeletion,
  type SampleGeneration,
} from './samples'

const model = (id: string, kind: Model['kind'], label = id): Model => ({
  id,
  apiKey: id,
  kind,
  label,
  description: '',
  publicRead: false,
  fields: [],
})

const articles = model('articles', 'collection', 'Articles')
const home = model('home', 'singleton', 'Home')
const hero = model('hero', 'block', 'Hero')

describe('samples', () => {
  it('keeps the count a whole number from 1 to 50, ten when it is not a number', () => {
    expect(normalizeCount(3)).toBe(3)
    expect(normalizeCount(3.8)).toBe(3)
    expect(normalizeCount(0)).toBe(1)
    expect(normalizeCount(-4)).toBe(1)
    expect(normalizeCount(500)).toBe(50)
    expect(normalizeCount(Number.NaN)).toBe(10)
    expect(normalizeCount('7')).toBe(10)
  })

  it('lists collections and singletons with their sample counts, never blocks', () => {
    const rows = sampleRows([articles, hero, home], {
      available: true,
      models: [{ modelId: 'articles', samples: 4, published: 3, edited: 0, linked: 0 }],
      linked: 0,
      assets: 0,
      unusedAssets: 0,
    })

    expect(rows.map((row) => [row.model.id, row.samples, row.published])).toEqual([
      ['articles', 4, 3],
      ['home', 0, 0],
    ])
    expect(totalSamples(rows)).toBe(4)
    expect(rows.map(hasUnpublishedSamples)).toEqual([true, false])
  })

  it('adds up the samples someone else changed, which removing them all would take', () => {
    const rows = sampleRows([articles, home], {
      available: true,
      models: [
        { modelId: 'articles', samples: 4, published: 3, edited: 2, linked: 0 },
        { modelId: 'home', samples: 1, published: 1, edited: 1, linked: 0 },
      ],
      linked: 0,
      assets: 0,
      unusedAssets: 0,
    })

    expect(rows.map((row) => row.edited)).toEqual([2, 1])
    expect(editedSamples(rows)).toBe(3)
  })

  it('warns only outside development, and only while samples are published', () => {
    const models = [
      { modelId: 'articles', samples: 5, published: 3, edited: 0, linked: 0 },
      { modelId: 'authors', samples: 2, published: 2, edited: 0, linked: 0 },
    ]
    const unpublished = [{ modelId: 'articles', samples: 5, published: 0, edited: 0, linked: 0 }]

    expect(
      publishedSamples({ available: false, models, linked: 0, assets: 0, unusedAssets: 0 }),
    ).toBe(5)
    expect(
      shouldWarnAboutSamples({ available: false, models, linked: 0, assets: 0, unusedAssets: 0 }),
    ).toBe(true)
    expect(
      shouldWarnAboutSamples({ available: true, models, linked: 0, assets: 0, unusedAssets: 0 }),
    ).toBe(false)
    expect(
      shouldWarnAboutSamples({
        available: false,
        models: unpublished,
        linked: 0,
        assets: 0,
        unusedAssets: 0,
      }),
    ).toBe(false)
    expect(
      shouldWarnAboutSamples({
        available: false,
        models: [],
        linked: 0,
        assets: 0,
        unusedAssets: 0,
      }),
    ).toBe(false)
  })

  it('tells a singleton whose record exists, as a sample or as the server said', () => {
    expect(
      singletonFilled({ model: home, samples: 1, published: 0, edited: 0, linked: 0 }, new Set()),
    ).toBe(true)
    expect(
      singletonFilled({ model: home, samples: 0, published: 0, edited: 0, linked: 0 }, new Set()),
    ).toBe(false)
    expect(
      singletonFilled(
        { model: home, samples: 0, published: 0, edited: 0, linked: 0 },
        new Set(['home']),
      ),
    ).toBe(true)
    expect(
      singletonFilled(
        { model: articles, samples: 3, published: 0, edited: 0, linked: 0 },
        new Set(['articles']),
      ),
    ).toBe(false)
  })

  it('offers to generate in every model but a singleton whose record exists', () => {
    const notes = model('notes', 'collection', 'Notes')
    const about = model('about', 'singleton', 'About')
    const rows = [
      { model: articles, samples: 3, published: 3, edited: 0, linked: 0 },
      { model: home, samples: 1, published: 1, edited: 0, linked: 0 },
      { model: about, samples: 0, published: 0, edited: 0, linked: 0 },
      { model: notes, samples: 0, published: 0, edited: 0, linked: 0 },
    ]

    const everyone = () => true

    expect(generatableModels(rows, new Set(), everyone)).toEqual([articles, about, notes])
    expect(generatableModels(rows, new Set(['about']), everyone)).toEqual([articles, notes])
  })

  it('leaves out the models the person may not generate in', () => {
    const notes = model('notes', 'collection', 'Notes')
    const rows = [
      { model: articles, samples: 0, published: 0, edited: 0, linked: 0 },
      { model: notes, samples: 0, published: 0, edited: 0, linked: 0 },
    ]

    expect(generatableModels(rows, new Set(), (target) => target.id !== 'notes')).toEqual([
      articles,
    ])
  })

  it('turns the choice of the form into the models to generate in', () => {
    const notes = model('notes', 'collection', 'Notes')

    expect(generateTargets([articles, notes], EVERY_MODEL)).toEqual([articles, notes])
    expect(generateTargets([articles, notes], 'notes')).toEqual([notes])
    expect(generateTargets([articles], 'home')).toEqual([])
  })

  it('generates in each model in turn and adds up what they made', async () => {
    const generate = vi.fn(async (target: Model): Promise<SampleGeneration> => ({
      created: [{ id: `${target.id}-1`, modelId: target.id, published: true }],
      unfilled:
        target.id === 'home' ? [{ modelId: 'home', field: 'cover', reason: 'no_assets' }] : [],
    }))

    const run = await generateSamples([articles, home], generate)

    expect(generate.mock.calls.map(([target]) => target.id)).toEqual(['articles', 'home'])
    expect(run).toEqual({
      created: [
        { id: 'articles-1', modelId: 'articles', published: true },
        { id: 'home-1', modelId: 'home', published: true },
      ],
      unfilled: [{ modelId: 'home', field: 'cover', reason: 'no_assets' }],
      filled: [],
      failure: null,
    })
  })

  it('passes over a singleton that already has its record and stops at any other refusal', async () => {
    const notes = model('notes', 'collection', 'Notes')
    const refusal = new ApiError(409, {}, 'converting')
    const generate = vi.fn(async (target: Model): Promise<SampleGeneration> => {
      if (target.id === 'home') throw new ApiError(403, {}, 'singleton_exists')
      if (target.id === 'notes') throw refusal

      return { created: [{ id: '1', modelId: target.id, published: false }], unfilled: [] }
    })

    const run = await generateSamples([home, articles, notes, hero], generate)

    expect(generate).toHaveBeenCalledTimes(3)
    expect(run).toEqual({
      created: [{ id: '1', modelId: 'articles', published: false }],
      unfilled: [],
      filled: ['home'],
      failure: { model: notes, error: refusal },
    })
  })

  it('sends a count for a collection only, and always whether to publish', () => {
    expect(generateInput(articles, 99, false)).toEqual({
      modelId: 'articles',
      count: 50,
      publish: false,
    })
    expect(generateInput(home, 5, true)).toEqual({ modelId: 'home', publish: true })
  })

  it('counts the records made, and those of other models', () => {
    const created = [
      { id: '1', modelId: 'articles', published: true },
      { id: '2', modelId: 'authors', published: true },
      { id: '3', modelId: 'authors', published: true },
    ]

    expect(createdCounts({ created, unfilled: [] }, 'articles')).toEqual({ total: 3, others: 2 })
    expect(createdCounts({ created: [], unfilled: [] }, 'articles')).toEqual({
      total: 0,
      others: 0,
    })
  })

  it('names the model of each field left empty, falling back to its ID', () => {
    const lines = unfilledLines(
      [
        { modelId: 'hero', field: 'image', reason: 'no_assets' },
        { modelId: 'gone', field: 'code', reason: 'no_sample' },
      ],
      (id) => (id === 'hero' ? hero : undefined),
    )

    expect(lines).toEqual([
      { key: 'hero.image', model: 'Hero', field: 'image', reason: 'no_assets' },
      { key: 'gone.code', model: 'gone', field: 'code', reason: 'no_sample' },
    ])
  })

  it('reads a refusal as a reason, invalid fields, or something unexpected', () => {
    expect(sampleProblem(new ApiError(403, {}, 'singleton_exists'))).toEqual({
      kind: 'reason',
      reason: 'singleton_exists',
    })
    expect(sampleProblem(new ApiError(409, {}, 'converting'))).toEqual({
      kind: 'reason',
      reason: 'converting',
    })
    expect(sampleProblem(new ApiError(422, { rank: 'not_unique' }))).toEqual({
      kind: 'fields',
      errors: [['rank', 'not_unique']],
    })
    expect(sampleProblem(new ApiError(500))).toEqual({ kind: 'unexpected' })
    expect(sampleProblem(new Error('offline'))).toEqual({ kind: 'unexpected' })
  })

  it('removes in batches until none remain, for one model or all', async () => {
    const batches: SampleDeletion[] = [
      { deleted: 100, deletedAssets: 0, remaining: 153 },
      { deleted: 100, deletedAssets: 0, remaining: 53 },
      { deleted: 50, deletedAssets: 3, remaining: 0 },
    ]
    const remove = vi.fn(async () => batches.shift() as SampleDeletion)

    expect(await removeSamples(null, remove)).toEqual({ records: 250, assets: 3 })
    expect(remove).toHaveBeenCalledTimes(3)
    expect(remove).toHaveBeenNthCalledWith(1, {})

    const one = vi.fn(async () => ({ deleted: 2, deletedAssets: 0, remaining: 0 }))

    expect(await removeSamples('articles', one)).toEqual({ records: 2, assets: 0 })
    expect(one).toHaveBeenCalledWith({ modelId: 'articles' })
  })

  it('converts in batches until none remain, and stops when a batch converts nothing', async () => {
    const batches: SampleConversion[] = [
      { kept: 100, remaining: 30 },
      { kept: 30, remaining: 0 },
    ]
    const convert = vi.fn(async () => batches.shift() as SampleConversion)

    expect(await convertSamples(null, convert)).toBe(130)
    expect(convert).toHaveBeenCalledTimes(2)
    expect(convert).toHaveBeenNthCalledWith(1, {})

    const stuck = vi.fn(async () => ({ kept: 0, remaining: 4 }))

    expect(await convertSamples('articles', stuck)).toBe(0)
    expect(stuck).toHaveBeenCalledOnce()
    expect(stuck).toHaveBeenCalledWith({ modelId: 'articles' })
  })

  it('goes on while a batch removes only sample files', async () => {
    const batches: SampleDeletion[] = [
      { deleted: 100, deletedAssets: 0, remaining: 120 },
      { deleted: 0, deletedAssets: 100, remaining: 20 },
      { deleted: 0, deletedAssets: 20, remaining: 0 },
    ]
    const remove = vi.fn(async () => batches.shift() as SampleDeletion)

    expect(await removeSamples(null, remove)).toEqual({ records: 100, assets: 120 })
    expect(remove).toHaveBeenCalledTimes(3)
  })

  it('stops when a batch removes nothing, so the loop cannot run forever', async () => {
    const remove = vi.fn(async () => ({ deleted: 0, deletedAssets: 0, remaining: 3 }))

    expect(await removeSamples(null, remove)).toEqual({ records: 0, assets: 0 })
    expect(remove).toHaveBeenCalledTimes(1)
  })
})

describe('example project', () => {
  const status = (changes: Partial<ExampleStatus> = {}): ExampleStatus => ({
    installed: true,
    models: [{ id: 'm1', apiKey: 'projects', label: 'Projects', kind: 'collection', records: 4 }],
    records: 4,
    changed: 0,
    edited: 0,
    assets: 6,
    blockedBy: [],
    locked: false,
    allowed: true,
    ...changes,
  })

  it('may be removed unless schema editing is locked or a field of the person links to it', () => {
    expect(canRemoveExample(status())).toBe(true)
    expect(canRemoveExample(status({ locked: true }))).toBe(false)
    expect(canRemoveExample(status({ allowed: false }))).toBe(false)
    expect(
      canRemoveExample(status({ blockedBy: [{ modelId: 'x', model: 'Posts', field: 'Project' }] })),
    ).toBe(false)
  })

  it('asks for the project name only while records someone made theirs would go', () => {
    expect(exampleNeedsName(status())).toBe(false)
    expect(exampleNeedsName(status({ edited: 2 }))).toBe(true)
    expect(exampleNeedsName(status({ changed: 1 }))).toBe(true)
  })

  it('lists the fields that keep it, each with its model', () => {
    expect(
      exampleBlockers(
        status({
          blockedBy: [
            { modelId: 'posts', model: 'Posts', field: 'Project' },
            { modelId: 'posts', model: 'Posts', field: 'Related' },
          ],
        }),
      ),
    ).toEqual([
      { key: 'posts.Project', model: 'Posts', field: 'Project' },
      { key: 'posts.Related', model: 'Posts', field: 'Related' },
    ])
  })

  it('names labels as a sentence', () => {
    expect(listLabels(['Projects'], 'en')).toBe('Projects')
    expect(listLabels(['Projects', 'Clients', 'Team'], 'en')).toBe('Projects, Clients, and Team')
    expect(listLabels(['Projects', 'Clients'], 'ca')).toBe('Projects i Clients')
  })

  it('removes it batch by batch until the server says it is done', async () => {
    const batches: ExampleDeletion[] = [
      { deleted: 100, remaining: 150, models: 0, deletedAssets: 0, done: false },
      { deleted: 100, remaining: 50, models: 0, deletedAssets: 0, done: false },
      { deleted: 50, remaining: 0, models: 7, deletedAssets: 12, done: true },
    ]
    const remove = vi.fn(() => Promise.resolve(batches.shift() as ExampleDeletion))

    expect(await removeExample('Studio', remove)).toEqual({
      models: 7,
      records: 250,
      assets: 12,
      done: true,
    })
    expect(remove).toHaveBeenCalledTimes(3)
    expect(remove).toHaveBeenCalledWith({ confirm: 'Studio' })
  })

  it('sends no confirmation when none is needed, and finishes in one call when nothing waits', async () => {
    const remove = vi.fn(() =>
      Promise.resolve({ deleted: 0, remaining: 0, models: 2, deletedAssets: 0, done: true }),
    )

    expect(await removeExample(null, remove)).toEqual({
      models: 2,
      records: 0,
      assets: 0,
      done: true,
    })
    expect(remove).toHaveBeenCalledWith({})
  })

  it('stops when a batch removes nothing and is not the last', async () => {
    const remove = vi.fn(() =>
      Promise.resolve({ deleted: 0, remaining: 5, models: 0, deletedAssets: 0, done: false }),
    )

    expect((await removeExample(null, remove)).done).toBe(false)
    expect(remove).toHaveBeenCalledTimes(1)
  })

  it('lets a refusal through, with what was removed before it kept in the server', async () => {
    const refusal = new ApiError(409, {}, 'in_use')
    const remove = vi.fn(() => Promise.reject(refusal))

    await expect(removeExample(null, remove)).rejects.toBe(refusal)
  })
})
