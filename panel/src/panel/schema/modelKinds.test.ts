import { describe, expect, it } from 'vitest'
import {
  areaOf,
  builderRoute,
  inArea,
  isContentKind,
  isShownKind,
  MODEL_KIND_ICONS,
  modelKinds,
  requestedKind,
} from './modelKinds'
import type { Model, ModelKind } from './types'

const model = (kind: ModelKind): Model => ({
  id: `m_${kind}`,
  apiKey: kind,
  kind,
  label: kind,
  description: '',
  publicRead: false,
  fields: [],
})

describe('model kinds', () => {
  it('offers collections and singletons for a new model, with their icons and texts', () => {
    expect(modelKinds()).toEqual([
      {
        kind: 'collection',
        icon: MODEL_KIND_ICONS.collection,
        label: 'panel.kinds.collection',
        hint: 'panel.kindHints.collection',
      },
      {
        kind: 'singleton',
        icon: MODEL_KIND_ICONS.singleton,
        label: 'panel.kinds.singleton',
        hint: 'panel.kindHints.singleton',
      },
    ])
  })

  it('lists collections and singletons as models, and blocks and forms apart', () => {
    expect(areaOf('collection')).toBe('models')
    expect(areaOf('singleton')).toBe('models')
    expect(areaOf('block')).toBe('blocks')
    expect(areaOf('form')).toBe('forms')
    expect(inArea(model('singleton'), 'models')).toBe(true)
    expect(inArea(model('block'), 'models')).toBe(false)
    expect(inArea(model('block'), 'blocks')).toBe(true)
  })

  it('hides form models while no package offers forms', () => {
    expect(isShownKind('form')).toBe(false)
    expect(isShownKind('block')).toBe(true)
    expect(inArea(model('form'), 'models')).toBe(false)
    expect(inArea(model('form'), 'forms')).toBe(false)
  })

  it('starts a new model as the registered kind an address asks for, and as the default otherwise', () => {
    expect(requestedKind('singleton')).toBe('singleton')
    expect(requestedKind('')).toBeUndefined()
    expect(requestedKind(null)).toBeUndefined()
    expect(requestedKind(undefined)).toBeUndefined()
    expect(requestedKind('form')).toBeUndefined()
    expect(requestedKind('block')).toBeUndefined()
  })

  it('holds content only in collections and singletons', () => {
    expect(isContentKind('collection')).toBe(true)
    expect(isContentKind('singleton')).toBe(true)
    expect(isContentKind('block')).toBe(false)
    expect(isContentKind('form')).toBe(false)
  })

  it('opens each model’s builder under its own area', () => {
    expect(builderRoute(model('collection'))).toEqual({
      name: 'model',
      params: { id: 'm_collection' },
    })
    expect(builderRoute(model('form'))).toEqual({ name: 'form', params: { id: 'm_form' } })
    expect(builderRoute(model('block'))).toEqual({ name: 'block', params: { id: 'm_block' } })
  })
})
