import { describe, expect, it } from 'vitest'
import { findModels, modelListReorderMode, sortFromQuery, sortModels } from './modelList'

const models = [
  { label: 'Notícies', apiKey: 'news' },
  { label: 'Home page', apiKey: 'home' },
  { label: 'Team members', apiKey: 'person' },
]

describe('findModels', () => {
  it('finds models by label or API name, without case or accents, in list order', () => {
    expect(findModels(models, 'NOTICIES')).toEqual([models[0]])
    expect(findModels(models, 'person')).toEqual([models[2]])
    expect(findModels(models, 'e')).toEqual(models)
    expect(findModels(models, 'home team')).toEqual([])
  })

  it('lists every model for an empty search', () => {
    expect(findModels(models, '  ')).toEqual(models)
  })
})

describe('sortFromQuery', () => {
  it('reads A–Z and Z–A from the address, and the stored order otherwise', () => {
    expect(sortFromQuery('az')).toBe('az')
    expect(sortFromQuery('za')).toBe('za')
    expect(sortFromQuery(undefined)).toBe('manual')
    expect(sortFromQuery('manual')).toBe('manual')
    expect(sortFromQuery('label')).toBe('manual')
    expect(sortFromQuery(['az'])).toBe('manual')
  })
})

describe('sortModels', () => {
  const unsorted = [
    { label: 'Team members', apiKey: 'person' },
    { label: 'àrees', apiKey: 'area' },
    { label: 'Home page', apiKey: 'home' },
    { label: 'Home Page', apiKey: 'homepage' },
  ]

  it('keeps the stored order for Manual, in a copy', () => {
    const sorted = sortModels(unsorted, 'manual', 'en')

    expect(sorted).toEqual(unsorted)
    expect(sorted).not.toBe(unsorted)
  })

  it('sorts by label without case or accents, the API name breaking ties', () => {
    expect(sortModels(unsorted, 'az', 'en').map((model) => model.apiKey)).toEqual([
      'area',
      'home',
      'homepage',
      'person',
    ])
    expect(sortModels(unsorted, 'za', 'en').map((model) => model.apiKey)).toEqual([
      'person',
      'homepage',
      'home',
      'area',
    ])
  })

  it('never changes the list it sorts', () => {
    sortModels(unsorted, 'az', 'en')

    expect(unsorted[0]?.apiKey).toBe('person')
  })
})

describe('modelListReorderMode', () => {
  it('drags only in the stored order, saying when a sort stands in the way', () => {
    expect(modelListReorderMode({ editable: true, searching: false, sorted: true })).toBe('sorted')
    expect(modelListReorderMode({ editable: true, searching: true, sorted: true })).toBe('sorted')
    expect(modelListReorderMode({ editable: false, searching: false, sorted: true })).toBe('off')
  })

  it('drags only while the schema can change and nothing is searched', () => {
    expect(modelListReorderMode({ editable: true, searching: false })).toBe('ready')
    expect(modelListReorderMode({ editable: true, searching: true })).toBe('searching')
    expect(modelListReorderMode({ editable: false, searching: false })).toBe('off')
    expect(modelListReorderMode({ editable: false, searching: true })).toBe('off')
  })
})
