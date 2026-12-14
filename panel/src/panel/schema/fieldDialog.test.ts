import { describe, expect, it } from 'vitest'
import { registries } from '../registries'
import {
  canGenerate,
  dialogTabOf,
  hasValidationsTab,
  isFieldDialogErrorShown,
  offeredValidations,
  tabsWithErrors,
} from './fieldDialog'

describe('dialogTabOf', () => {
  it('places each error on the tab of its input', () => {
    expect(dialogTabOf('apiKey')).toBe('settings')
    expect(dialogTabOf('settings.options')).toBe('settings')
    expect(dialogTabOf('validations.length.max')).toBe('validations')
    expect(dialogTabOf('settings.extensions')).toBe('validations')
    expect(dialogTabOf('required')).toBe('validations')
    expect(dialogTabOf('default')).toBe('default')
    expect(dialogTabOf('presentation.width')).toBe('presentation')
    expect(dialogTabOf('titleField')).toBe('presentation')
    expect(dialogTabOf('condition')).toBe('presentation')
    expect(dialogTabOf('condition.values.1')).toBe('presentation')
    expect(dialogTabOf('conditional')).toBe('settings')
  })

  it('lists the tabs with errors in dialog order', () => {
    expect(tabsWithErrors(['presentation.editor', 'label', 'presentation.width'])).toEqual([
      'settings',
      'presentation',
    ])
    expect(tabsWithErrors([])).toEqual([])
  })
})

describe('isFieldDialogErrorShown', () => {
  it('places only the errors an input shows', () => {
    expect(isFieldDialogErrorShown('apiKey')).toBe(true)
    expect(isFieldDialogErrorShown('settings.options')).toBe(true)
    expect(isFieldDialogErrorShown('validations.length.max')).toBe(true)
    expect(isFieldDialogErrorShown('settings.single')).toBe(false)
    expect(isFieldDialogErrorShown('presentation.unknown')).toBe(false)
  })

  it('places a condition’s errors only while a condition editor shows them', () => {
    expect(isFieldDialogErrorShown('condition.field')).toBe(false)

    registries.conditionEditors.add({ component: {} })

    expect(isFieldDialogErrorShown('condition')).toBe(true)
    expect(isFieldDialogErrorShown('condition.values.1')).toBe(true)
    expect(isFieldDialogErrorShown('conditional')).toBe(false)
  })
})

describe('generation', () => {
  it('is offered to text, long text, and SEO fields of models of content', () => {
    expect(canGenerate('text', 'collection')).toBe(true)
    expect(canGenerate('longText', 'singleton')).toBe(true)
    expect(canGenerate('seo', 'collection')).toBe(true)
    expect(canGenerate('slug', 'collection')).toBe(false)
    expect(canGenerate('text', 'block')).toBe(false)
    expect(canGenerate('text', 'form')).toBe(false)
  })

  it('places its errors in its tab, only while a generation editor shows them', () => {
    expect(dialogTabOf('generation.instruction')).toBe('generation')
    expect(isFieldDialogErrorShown('generation.instruction')).toBe(false)

    registries.generationEditors.add({ component: {}, label: 'AI', offers: () => true })

    expect(isFieldDialogErrorShown('generation')).toBe(true)
    expect(isFieldDialogErrorShown('generation.fields.0')).toBe(true)
    expect(isFieldDialogErrorShown('generations')).toBe(false)
  })
})

describe('offeredValidations', () => {
  const record = { inBlock: false, inForm: false }
  const form = { inBlock: false, inForm: true }

  it('offers "must be ticked" to a form’s yes or no only', () => {
    expect(offeredValidations('boolean', form)).toEqual(['accepted'])
    expect(offeredValidations('boolean', record)).toEqual([])
    expect(offeredValidations('boolean', { inBlock: true, inForm: false })).toEqual([])
  })

  it('never offers Unique in a block or a form', () => {
    expect(offeredValidations('text', record)).toContain('unique')
    expect(offeredValidations('text', form)).not.toContain('unique')
    expect(offeredValidations('text', { inBlock: true, inForm: false })).not.toContain('unique')
  })

  it('leaves a yes or no outside forms without a Validations tab', () => {
    expect(hasValidationsTab('boolean', record)).toBe(false)
    expect(hasValidationsTab('boolean', form)).toBe(true)
    expect(hasValidationsTab('text', record)).toBe(true)
  })
})
