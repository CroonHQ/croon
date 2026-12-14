import { conditionEditor, generationEditor } from '../registries'
import { fieldType } from './fieldTypes'
import { isContentKind } from './modelKinds'
import type { FieldTypeName, ModelKind, ValidationName } from './types'

/** Where a field sits, which narrows the validations it is offered. */
export interface FieldPlace {
  /** Whether the field belongs to a block model. */
  inBlock: boolean
  /** Whether the field belongs to a form. */
  inForm: boolean
}

/**
 * The validations the field dialog offers a field of `type`: those its
 * type supports, but never Unique in a block, whose values live inside
 * other records, nor in a form, where a refused submission would tell a
 * visitor what others sent; and "must be ticked" only in a form.
 */
export function offeredValidations(type: FieldTypeName, place: FieldPlace): ValidationName[] {
  return fieldType(type).validations.filter((name) => {
    if (name === 'unique') return !place.inBlock && !place.inForm
    if (name === 'accepted') return place.inForm

    return true
  })
}

/**
 * Whether the field dialog has a Validations tab: for a field that can be
 * required or has validations on offer, so not for a yes or no outside a
 * form.
 */
export function hasValidationsTab(type: FieldTypeName, place: FieldPlace): boolean {
  return fieldType(type).canBeRequired !== false || offeredValidations(type, place).length > 0
}

/** The settings error keys that the settings parts show next to an input. */
export const SETTINGS_ERROR_KEYS: readonly string[] = [
  'settings',
  'settings.min',
  'settings.max',
  'settings.kinds',
  'settings.extensions',
  'settings.minSize',
  'settings.maxSize',
  'settings.aspectRatio',
  'settings.options',
  'settings.source',
  'settings.toolbar',
  'settings.titleLimit',
  'settings.descriptionLimit',
]

/** The field types whose value can be generated from other fields, as on the server (`Generation::TYPES`). */
const GENERATED_TYPES: readonly FieldTypeName[] = ['text', 'longText', 'seo']

/** Whether a field of `type` in a model of `kind` can be generated. */
export function canGenerate(type: FieldTypeName, kind: ModelKind): boolean {
  return GENERATED_TYPES.includes(type) && isContentKind(kind)
}

/**
 * Whether `key` is the error key of a generation or of a part of it, such
 * as `generation.instruction`.
 */
export function isGenerationKey(key: string): boolean {
  return key === 'generation' || key.startsWith('generation.')
}

/**
 * Whether `key` is the error key of a condition or of a part of it, such
 * as `condition.values.1`.
 */
export function isConditionKey(key: string): boolean {
  return key === 'condition' || key.startsWith('condition.')
}

/**
 * Whether the field dialog shows the error of `key` next to an input; a
 * condition's and a generation's, only while their editor shows them.
 */
export function isFieldDialogErrorShown(key: string): boolean {
  return (
    (isConditionKey(key) && conditionEditor() !== undefined) ||
    (isGenerationKey(key) && generationEditor() !== undefined) ||
    ['label', 'apiKey', 'localized', 'default', 'titleField'].includes(key) ||
    SETTINGS_ERROR_KEYS.includes(key) ||
    [
      'presentation.editor',
      'presentation.help',
      'presentation.placeholder',
      'presentation.prefix',
      'presentation.width',
    ].includes(key) ||
    key.startsWith('validations.')
  )
}

/** The tabs of the field dialog, in order. */
export const FIELD_DIALOG_TABS = [
  'settings',
  'validations',
  'default',
  'presentation',
  'generation',
] as const

export type FieldDialogTab = (typeof FIELD_DIALOG_TABS)[number]

/**
 * The tab of the field dialog holding the input of an API error key, such
 * as `settings.options`, `validations.length.max`, `titleField`, or
 * `condition.field`.
 */
export function dialogTabOf(key: string): FieldDialogTab {
  if (
    key === 'required' ||
    key === 'validations' ||
    key.startsWith('validations.') ||
    key === 'settings.extensions'
  )
    return 'validations'
  if (key === 'default') return 'default'
  if (isGenerationKey(key)) return 'generation'
  if (
    key === 'presentation' ||
    key.startsWith('presentation.') ||
    key === 'titleField' ||
    isConditionKey(key)
  )
    return 'presentation'

  return 'settings'
}

/** The tabs holding an error, in dialog order. */
export function tabsWithErrors(keys: readonly string[]): FieldDialogTab[] {
  const failing = new Set(keys.map(dialogTabOf))

  return FIELD_DIALOG_TABS.filter((tab) => failing.has(tab))
}
