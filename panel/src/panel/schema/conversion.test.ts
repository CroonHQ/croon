import { describe, expect, it, vi } from 'vitest'
import {
  adjustmentMessages,
  changeOf,
  conversionEffect,
  createLoopGuard,
  sampleIds,
  initialTargetSettings,
  isActive,
  isTranslationChange,
  needsSettings,
  progressPercent,
  reportRows,
  runJob,
  targetVariants,
  type ConversionJob,
} from './conversion'
import { variantOf } from './fieldVariants'
import type { Field } from './types'

function job(overrides: Partial<ConversionJob> = {}): ConversionJob {
  return {
    id: 'job-1',
    kind: 'fields.convert',
    subject: 'm_news',
    state: 'checking',
    input: { modelId: 'm_news', fieldId: 'f_title', type: 'slug', settings: {}, from: field() },
    progress: { processed: 0, total: 400 },
    report: {},
    stale: false,
    error: null,
    ...overrides,
  }
}

function field(overrides: Partial<Field> = {}): Field {
  return {
    id: 'f_title',
    apiKey: 'title',
    type: 'text',
    label: 'Title',
    required: false,
    localized: false,
    default: null,
    settings: {},
    validations: {},
    presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
    ...overrides,
  }
}

describe('field conversion', () => {
  it('starts the same change again, of type or of translation', () => {
    expect(changeOf(job())).toEqual({ type: 'slug', settings: {} })

    const off = job({
      input: {
        modelId: 'm_news',
        fieldId: 'f_title',
        localized: false,
        fromLocale: 'en',
        from: field(),
      },
    })
    const on = job({
      input: {
        modelId: 'm_news',
        fieldId: 'f_title',
        localized: true,
        copyToAll: true,
        from: field(),
      },
    })

    expect(isTranslationChange(off.input)).toBe(true)
    expect(isTranslationChange(job().input)).toBe(false)
    expect(changeOf(off)).toEqual({ localized: false, fromLocale: 'en' })
    expect(changeOf(on)).toEqual({ localized: true, copyToAll: true })
  })

  it('runs batches until the job stops running', async () => {
    const batches = [
      job({ progress: { processed: 200, total: 400 } }),
      job({ state: 'checked', progress: { processed: 400, total: 400 } }),
    ]
    const run = vi.fn(async () => batches.shift() as ConversionJob)
    const progress = vi.fn()

    const last = await runJob(job(), run, progress)

    expect(run).toHaveBeenCalledTimes(2)
    expect(progress.mock.calls.map(([seen]) => progressPercent(seen))).toEqual([50, 100])
    expect(last.state).toBe('checked')
  })

  it('pauses when told to, and stops on an error', async () => {
    const run = vi.fn(async () => job({ error: 'schema_locked', state: 'converting' }))

    expect(await runJob(job(), run, undefined, () => true)).toEqual(job())
    expect(run).not.toHaveBeenCalled()
    expect((await runJob(job({ state: 'converting' }), run)).error).toBe('schema_locked')
    expect(run).toHaveBeenCalledTimes(1)
  })

  it('runs one loop at a time', async () => {
    const guard = createLoopGuard()
    let release: (job: ConversionJob) => void = () => {}
    const slow = vi.fn(
      () =>
        new Promise<ConversionJob>((resolve) => {
          release = resolve
        }),
    )
    const firstProgress = vi.fn()
    const first = runJob(job(), slow, firstProgress, guard.start())
    const secondStopped = guard.start()

    release(job({ progress: { processed: 200, total: 400 } }))
    await first

    // The first loop stops after the request it had in flight; the second goes on.
    expect(slow).toHaveBeenCalledTimes(1)
    expect(firstProgress).not.toHaveBeenCalled()
    expect(secondStopped()).toBe(false)
    guard.stop()
    expect(secondStopped()).toBe(true)
  })

  it('names every sampled record once', () => {
    expect(
      sampleIds({
        records: {
          kept: { count: 1, samples: ['a'] },
          changed: { count: 1, samples: ['b'] },
          cleared: { count: 0, samples: [] },
        },
        uniqueConflicts: { count: 1, samples: ['b', 'c'] },
        invalid: { count: 1, samples: ['a'] },
        examples: [{ id: 'd', from: 'x', to: 'y' }],
      }),
    ).toEqual(['a', 'b', 'c', 'd'])
  })

  it('measures progress', () => {
    expect(progressPercent(job({ progress: { processed: 1, total: 3 } }))).toBe(33)
    expect(progressPercent(job({ progress: { processed: 0, total: 0 } }))).toBe(0)
    expect(progressPercent(job({ state: 'checked', progress: { processed: 0, total: 0 } }))).toBe(
      100,
    )
    expect(isActive(job({ state: 'checked' }))).toBe(true)
    expect(isActive(job({ state: 'done' }))).toBe(false)
  })

  it('offers the variants of the targets once each', () => {
    const variants = targetVariants([
      { type: 'longText', settings: { format: 'html' } },
      { type: 'slug', settings: {} },
      { type: 'longText', settings: { format: 'html' } },
    ])

    expect(variants.map((variant) => variant.name)).toEqual(['html', 'slug'])
  })

  it('starts a target with the settings the field already has', () => {
    const options = [{ value: 'a', label: 'A' }]

    expect(
      initialTargetSettings(
        variantOf('multiSelect', {}),
        field({ type: 'select', settings: { options } }),
      ),
    ).toEqual({ options })
    expect(
      initialTargetSettings(
        variantOf('longText', { format: 'html' }),
        field({ type: 'longText', settings: { format: 'html', toolbar: ['bold'] } }),
      ),
    ).toEqual({ format: 'html', toolbar: ['bold'] })
    expect(needsSettings(variantOf('slug', {}))).toBe(true)
    expect(needsSettings(variantOf('longText', { format: 'plain' }))).toBe(false)
  })

  it('lists the outcomes of a check, worst first, each with its examples', () => {
    const example = { id: 'b', from: 'Hello', to: null }

    expect(
      reportRows({
        records: {
          kept: { count: 3, samples: ['a'] },
          changed: { count: 0, samples: [] },
          cleared: { count: 1, samples: ['b'] },
        },
        examples: [example],
      }),
    ).toEqual([
      { outcome: 'cleared', count: 1, samples: ['b'], examples: [example] },
      { outcome: 'kept', count: 3, samples: ['a'], examples: [] },
    ])
    expect(reportRows({})).toEqual([])
  })

  it('says what a conversion does to values, and leaves unknown ones to the check', () => {
    const effect = (from: string, fromSettings: object, to: string, toSettings: object) =>
      conversionEffect(
        variantOf(from as Field['type'], fromSettings as Record<string, unknown>),
        variantOf(to as Field['type'], toSettings as Record<string, unknown>),
      )

    expect(effect('text', {}, 'slug', {})).toBe('slug')
    expect(effect('text', {}, 'longText', { format: 'markdown' })).toBe('asIs')
    expect(effect('longText', { format: 'html' }, 'text', {})).toBe('oneLineHtml')
    expect(effect('number', { integer: false }, 'number', { integer: true })).toBe('rounded')
    expect(effect('dateTime', { includeTime: true }, 'dateTime', { includeTime: false })).toBe(
      'dateOnly',
    )
    expect(effect('relations', {}, 'relation', {})).toBe('first')
    expect(effect('color', {}, 'json', {})).toBe('checked')
  })

  it('describes what the schema loses', () => {
    expect(
      adjustmentMessages(
        {
          validations: ['pattern'],
          editor: { from: 'dropdown', to: 'checkboxes' },
          default: 'cleared',
          titleField: true,
          references: [{ field: 'f_slug', setting: 'source' }],
        },
        [field({ id: 'f_slug', label: 'Address', type: 'slug' })],
      ),
    ).toEqual([
      { key: 'validation', values: { name: 'pattern' } },
      { key: 'editor', values: { from: 'dropdown', to: 'checkboxes' } },
      { key: 'defaultCleared', values: {} },
      { key: 'titleField', values: {} },
      { key: 'reference', values: { field: 'Address' } },
    ])
  })
})
