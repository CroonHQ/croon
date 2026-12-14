import { describe, expect, it } from 'vitest'
import { relationIds, relationModels, withLinked, withoutLinked } from './relations'

describe('relationIds', () => {
  it('reads one ID, a list, or nothing', () => {
    expect(relationIds('a')).toEqual(['a'])
    expect(relationIds(['a', 2, 'b'])).toEqual(['a', 'b'])
    expect(relationIds(null)).toEqual([])
  })
})

describe('relationModels', () => {
  it('lists the models of the settings, ignoring anything else', () => {
    expect(relationModels({ settings: { models: ['m_a', 3, 'm_b'] } })).toEqual(['m_a', 'm_b'])
    expect(relationModels({ settings: {} })).toEqual([])
  })
})

describe('withLinked', () => {
  it('adds records after the linked ones, each once', () => {
    expect(withLinked(['a'], ['b', 'a', 'b', 'c'], true)).toEqual(['a', 'b', 'c'])
    expect(withLinked(null, ['a'], true)).toEqual(['a'])
  })

  it('replaces the record of a single relation', () => {
    expect(withLinked('a', ['b'], false)).toBe('b')
    expect(withLinked('a', [], false)).toBe('a')
    expect(withLinked(null, [], false)).toBeNull()
  })
})

describe('withoutLinked', () => {
  it('removes one record and keeps the order of the others', () => {
    expect(withoutLinked(['a', 'b', 'c'], 'b', true)).toEqual(['a', 'c'])
  })

  it('leaves no value once nothing is linked', () => {
    expect(withoutLinked(['a'], 'a', true)).toBeNull()
    expect(withoutLinked('a', 'a', false)).toBeNull()
  })
})
