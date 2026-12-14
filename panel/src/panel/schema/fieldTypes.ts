import { registries } from '../registries'
import type { Field, FieldTypeName, LongTextFormat, ValidationName } from './types'

/** Editors of a field, the default first. */
export type EditorList = [string, ...string[]]

export interface FieldTypeEntry {
  name: FieldTypeName
  /** Validations the type supports, as the server declares them. */
  validations: ValidationName[]
  /** Editors the record editor offers for the type with these settings. */
  editors: (settings: Record<string, unknown>) => EditorList
  /** Whether a value of the type can name a record. */
  canBeTitle: boolean
  /** Whether new records can start with a default value. */
  acceptsDefault: boolean
  /**
   * Whether a field of the type can be required, as it can when absent: not
   * one that always holds an answer, as a yes or no does.
   */
  canBeRequired?: boolean
  /**
   * For a type that always holds an answer, the value a field without a
   * default starts at (no for a yes or no), as the server's type says.
   */
  startingValue?: unknown
  /** Whether the server indexes its values, so lists can filter and sort by them. */
  indexed: boolean
  /** The setting that lists the block models its values hold blocks of, for a type that holds blocks. */
  blockSetting?: string
  /** Whether its editor has a toolbar of formatting options with these settings. */
  hasToolbar: (settings: Record<string, unknown>) => boolean
  /**
   * For a type that fits forms (the schema's `formTypes`), whether it does
   * with these settings; absent when any settings do.
   */
  fitsForms?: (settings: Record<string, unknown>) => boolean
}

const LONG_TEXT_EDITORS: Record<LongTextFormat, EditorList> = {
  plain: ['textarea'],
  markdown: ['markdown'],
  html: ['wysiwyg'],
}

function entry(
  name: FieldTypeName,
  validations: ValidationName[],
  editors: EditorList,
  options: {
    canBeTitle?: boolean
    acceptsDefault?: boolean
    canBeRequired?: boolean
    indexed?: boolean
  } = {},
): FieldTypeEntry {
  return {
    name,
    validations,
    editors: () => editors,
    canBeTitle: options.canBeTitle ?? false,
    acceptsDefault: options.acceptsDefault ?? true,
    canBeRequired: options.canBeRequired ?? true,
    indexed: options.indexed ?? true,
    hasToolbar: () => false,
  }
}

const TEXT = entry('text', ['unique', 'length', 'pattern', 'values'], ['input'], {
  canBeTitle: true,
})

/**
 * What each core field type allows, mirroring the server's field types,
 * which decide: the validations it supports, its editors, whether it can
 * name a record, whether it takes a default value, whether it can be
 * required, whether its values are indexed, the setting of the block
 * models it holds, whether its editor has a toolbar, and with which
 * settings it fits forms. The core registers them (`core.ts`); how the
 * panel offers types (families, variants, icons) lives in
 * `fieldVariants.ts`.
 */
export const CORE_FIELD_TYPES: FieldTypeEntry[] = [
  TEXT,
  {
    ...entry('longText', ['length'], ['textarea'], { indexed: false }),
    editors: (settings) => LONG_TEXT_EDITORS[longTextFormat(settings)],
    hasToolbar: (settings) => longTextFormat(settings) !== 'plain',
    // A form takes plain text: a visitor writes no Markdown or HTML.
    fitsForms: (settings) => longTextFormat(settings) === 'plain',
  },
  entry('number', ['unique', 'range'], ['input']),
  {
    ...entry('boolean', ['accepted'], ['switch', 'checkbox'], { canBeRequired: false }),
    startingValue: false,
  },
  entry('dateTime', [], ['input']),
  entry('select', [], ['dropdown', 'radios']),
  entry('multiSelect', [], ['checkboxes']),
  entry('url', ['unique'], ['input'], { canBeTitle: true }),
  entry('email', ['unique'], ['input'], { canBeTitle: true }),
  entry('relation', [], ['picker'], { acceptsDefault: false }),
  entry('relations', [], ['picker'], { acceptsDefault: false }),
  entry('link', [], ['picker'], { acceptsDefault: false }),
  entry('slug', ['unique', 'length'], ['input']),
  entry('color', [], ['picker']),
  entry('json', [], ['code'], { acceptsDefault: false, indexed: false }),
  entry('location', [], ['coordinates'], { acceptsDefault: false, indexed: false }),
  entry('media', [], ['library'], { acceptsDefault: false }),
  entry('gallery', [], ['library'], { acceptsDefault: false }),
  {
    ...entry('blocks', [], ['blocks'], { acceptsDefault: false, indexed: false }),
    blockSetting: 'models',
  },
  entry('seo', [], ['seo'], { acceptsDefault: false, indexed: false }),
]

/** Every registered field type, the core's first. */
export function fieldTypes(): readonly FieldTypeEntry[] {
  return registries.fieldTypes.all()
}

export function fieldType(type: FieldTypeName): FieldTypeEntry {
  return registries.fieldTypes.find(type) ?? TEXT
}

/**
 * Whether `field` needs a value: a required field of a type that can be
 * required. A yes or no a schema file marks required, written before it
 * could not be, needs none.
 */
export function needsValue(field: Pick<Field, 'type' | 'required'>): boolean {
  return field.required && fieldType(field.type).canBeRequired !== false
}

/**
 * The value `field` starts new records and blocks at: its default, or,
 * without one, its type's starting value (no for a yes or no).
 */
export function startingValue(field: Pick<Field, 'type' | 'default'>): unknown {
  return field.default ?? fieldType(field.type).startingValue ?? null
}

/** The format of a long text; fields written before formats existed are plain. */
export function longTextFormat(settings: Record<string, unknown>): LongTextFormat {
  const format = settings.format

  return format === 'markdown' || format === 'html' ? format : 'plain'
}

/** Editors that show an empty text input, where a placeholder makes sense. */
export const PLACEHOLDER_EDITORS = ['input', 'textarea', 'markdown', 'code']

/** Widths a field may take in the record editor, in percent. */
export const FIELD_WIDTHS = [25, 33, 50, 66, 75, 100] as const
