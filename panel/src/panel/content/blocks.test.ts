import { describe, expect, it } from 'vitest'
import { isReactive, isReadonly, reactive, readonly } from 'vue'
import type { Field, Model } from '../schema/types'
import {
  blockModelIds,
  blockSummary,
  blocksOf,
  duplicateBlock,
  hasErrorsInside,
  isKeyInside,
  newBlock,
} from './blocks'

function field(apiKey: string, type: Field['type'], extra: Partial<Field> = {}): Field {
  return {
    id: `f_${apiKey}`,
    apiKey,
    type,
    label: apiKey,
    required: false,
    localized: false,
    default: null,
    settings: {},
    validations: {},
    presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
    ...extra,
  }
}

const quote: Model = {
  id: 'm_quote',
  apiKey: 'quote',
  kind: 'block',
  label: 'Quote',
  description: '',
  publicRead: false,
  fields: [
    field('featured', 'boolean', { default: true }),
    field('text', 'longText'),
    field('author', 'text', { default: 'Anonymous' }),
  ],
}

describe('blocks', () => {
  it('reads only well-formed blocks', () => {
    expect(
      blocksOf([
        { id: 'a', type: 'm_quote', values: {} },
        { id: 'b', type: 'm_quote', values: [] },
        { id: 'c', type: 'm_quote' },
        'block',
      ]),
    ).toEqual([{ id: 'a', type: 'm_quote', values: {} }])
    expect(blocksOf(null)).toEqual([])
  })

  it('names the block models of a field that holds blocks', () => {
    expect(blockModelIds({ type: 'blocks', settings: { models: ['m_a', 3, 'm_b'] } })).toEqual([
      'm_a',
      'm_b',
    ])
    expect(blockModelIds({ type: 'text', settings: { models: ['m_c'] } })).toEqual([])
    expect(blockModelIds({ type: 'blocks', settings: {} })).toEqual([])
  })

  it('starts a block with its fields’ default values', () => {
    expect(newBlock(quote, 'id-1')).toEqual({
      id: 'id-1',
      type: 'm_quote',
      values: { featured: true, author: 'Anonymous' },
    })
  })

  it('starts a yes or no without a default at no', () => {
    const model = { ...quote, fields: [field('pinned', 'boolean'), field('text', 'longText')] }

    expect(newBlock(model, 'id-1').values).toEqual({ pinned: false })
  })

  it('copies a default value of the read-only schema', () => {
    const tags = field('tags', 'multiSelect', { default: ['news', 'events'] })
    const model = readonly({ ...quote, fields: [tags] }) as Model
    const block = newBlock(model, 'id-1')

    expect(block.values).toEqual({ tags: ['news', 'events'] })
    expect(isReadonly(block.values.tags)).toBe(false)
  })

  it('duplicates a block deeply, with a new ID', () => {
    const block = {
      id: 'a',
      type: 'm_quote',
      values: { items: [{ id: 'x', type: 'm', values: {} }] },
    }
    const copy = duplicateBlock(block, 'b')

    expect(copy).toEqual({ ...block, id: 'b' })
    expect(copy.values.items).not.toBe(block.values.items)
  })

  it('duplicates a block that holds reactive values, as nested blocks do in a form', () => {
    const items = reactive([{ id: 'x', type: 'm', values: { title: 'Teams' } }])
    const block = { id: 'a', type: 'm_grid', values: { items } }
    const copy = duplicateBlock(block, 'b')

    expect(copy).toEqual({ id: 'b', type: 'm_grid', values: { items: [...items] } })
    expect(isReactive(copy.values.items)).toBe(false)
  })

  it('sums a block up with its first text, without markup', () => {
    expect(
      blockSummary(
        { id: 'a', type: 'm_quote', values: { text: '<p>To be,</p><p>or not</p>' } },
        quote,
      ),
    ).toBe('To be, or not')
    expect(
      blockSummary({ id: 'a', type: 'm_quote', values: { text: '  ', author: 'Ada' } }, quote),
    ).toBe('Ada')
    expect(
      blockSummary({ id: 'a', type: 'm_quote', values: { author: 'x'.repeat(100) } }, quote),
    ).toHaveLength(80)
    expect(blockSummary({ id: 'a', type: 'm_quote', values: {} }, undefined)).toBe('')
  })

  it('finds errors inside a block by their place', () => {
    const errors = { 'sections.1.title': 'required', 'sections.10': 'invalid' }

    expect(isKeyInside('sections.1.title', 'sections.1')).toBe(true)
    expect(hasErrorsInside(errors, 'sections.1')).toBe(true)
    expect(hasErrorsInside(errors, 'sections.10')).toBe(true)
    expect(hasErrorsInside(errors, 'sections.2')).toBe(false)
  })
})
