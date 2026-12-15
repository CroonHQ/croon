import type { Navigation } from '../menu/menu'

/** The core's field types; they mirror the schema files: see https://croon.dev/docs/field-types. */
export type CoreFieldTypeName =
  | 'text'
  | 'longText'
  | 'number'
  | 'boolean'
  | 'dateTime'
  | 'select'
  | 'multiSelect'
  | 'url'
  | 'email'
  | 'relation'
  | 'relations'
  | 'link'
  | 'slug'
  | 'color'
  | 'json'
  | 'location'
  | 'media'
  | 'gallery'
  | 'blocks'
  | 'seo'

/**
 * A field type's name: one of the core's, or one a package adds (Pro's
 * plain names, or an extension's with its prefix, `acme.rating`).
 */
export type FieldTypeName = CoreFieldTypeName | (string & {})

/** What a long text is written in: see `LongTextFormat` on the server. */
export type LongTextFormat = 'plain' | 'markdown' | 'html'

/** Formatting options of a Markdown or HTML long text, in canonical order. */
export const TOOLBAR_OPTIONS = [
  'bold',
  'italic',
  'strikethrough',
  'code',
  'link',
  'heading2',
  'heading3',
  'heading4',
  'bulletList',
  'numberedList',
  'blockquote',
  'horizontalRule',
] as const

export type ToolbarOption = (typeof TOOLBAR_OPTIONS)[number]

/** The toolbar of a Markdown or HTML long text whose settings list none. */
export const DEFAULT_TOOLBAR: ToolbarOption[] = [
  'bold',
  'italic',
  'link',
  'heading2',
  'heading3',
  'bulletList',
  'numberedList',
]

/**
 * A block placed in a field that holds blocks, such as modular content:
 * its own ID, its block model's ID (`type`), and its values by API
 * name, as editors read and send them.
 */
export interface BlockValue {
  id: string
  type: string
  values: Record<string, unknown>
}

/** The value of a location field. */
export interface Location {
  latitude: number
  longitude: number
}

/**
 * What a model is: a collection or a singleton of content, a block placed
 * inside block fields, or a form, whose records are the submissions a
 * site posts (shown only while a package offers forms: see
 * `schema/modelKinds.ts`).
 */
export type ModelKind = 'collection' | 'singleton' | 'block' | 'form'

export interface SelectOption {
  value: string
  label: string
}

export type ValidationName = 'unique' | 'length' | 'range' | 'pattern' | 'values' | 'accepted'

/** Limits of `length` and `range`: both optional, at least one. */
export interface Bounds {
  min?: number
  max?: number
}

export interface PatternValidation {
  regex: string
  description: string
}

/** A form's yes or no that must be yes, with the message sites show when it is not. */
export interface AcceptedValidation {
  description: string
}

/** The validations that are on; the field's type says which it supports. */
export interface Validations {
  unique?: true
  length?: Bounds
  range?: Bounds
  pattern?: PatternValidation
  values?: string[]
  accepted?: AcceptedValidation
}

/** Width of a field in the record editor, in percent of the row. */
export type FieldWidth = 25 | 33 | 50 | 66 | 75 | 100

export interface Presentation {
  help: string
  placeholder: string
  /** One of the editors of the field's type: see `fieldTypes.ts`. */
  editor: string
  width: FieldWidth
  /** Shown before a slug's input, such as `products/`; absent when there is none. */
  prefix?: string
}

export interface Field {
  id: string
  apiKey: string
  type: FieldTypeName
  label: string
  required: boolean
  localized: boolean
  default: unknown
  settings: Record<string, unknown>
  validations: Validations
  presentation: Presentation
  /** Shows the field only while another field has given values; absent or null for always. */
  condition?: Condition | null
  /** Generates the field's value from other fields of the record; absent or null for not. */
  generation?: Generation | null
}

/**
 * How a field's value may be generated: from `fields` (IDs of the same
 * model), following `instruction`, with at most `limit` characters.
 * Stored by the core; only a package generates anything with it.
 */
export interface Generation {
  fields: string[]
  instruction: string
  limit?: number | null
}

/**
 * When a field or a group shows: while the field `field` (an ID of the same
 * model) has one of `values`. Stored by the core; what it means is up to the
 * interpreter a package registers (`registries.fieldConditions`), and
 * without one every field shows.
 */
export interface Condition {
  field: string
  values: (string | boolean)[]
}

export type SectionKind = 'tab' | 'group'

/** A tab or a group of a model's layout. Only groups can start collapsed. */
export interface Section {
  /** Absent on a section the server has not stored yet: it makes one up. */
  id?: string
  kind: SectionKind
  label: string
  collapsed?: boolean
  /** Shows a group only while another field has given values; never on a tab. */
  condition?: Condition | null
  items: LayoutItem[]
}

/** A field ID or a section. */
export type LayoutItem = string | Section

/**
 * The columns of a model's record list chosen in the builder: fields after
 * the record title, in order, and whether the built-in columns show.
 */
export interface ListColumns {
  fields: string[]
  languages: boolean
  status: boolean
  updated: boolean
}

export interface Model {
  id: string
  apiKey: string
  kind: ModelKind
  label: string
  description: string
  publicRead: boolean
  /** The languages new records start with; absent for every language (`all`). */
  newRecordLocales?: NewRecordLocales
  /** The field records are named after; absent for the default title. */
  titleField?: string
  fields: Field[]
  /** Present only when the model has tabs or groups. */
  layout?: LayoutItem[]
  /** Absent when the record list chooses its columns by itself. */
  listColumns?: ListColumns
  /** Saving a record publishes it too; absent when off, and never on blocks. */
  publishOnSave?: boolean
  /** Drafts may be saved before they are complete; absent when off, and never on blocks. */
  incompleteDrafts?: boolean
  /** Every record is written in every public language; absent when off, and never on blocks. */
  allLocalesRequired?: boolean
  /** Its records hold personal data, left out of export packages unless asked; absent when off, and never on blocks. */
  personalData?: boolean
  /** The media or gallery field whose first image shows next to records; absent for none. */
  previewImageField?: string
  /** The order its records are listed in; absent for the default (last changed first). */
  defaultOrder?: DefaultOrder
  /** Fields that describe a record's page where its SEO field is empty; absent for none. */
  seoFallbacks?: SeoFallbacks
}

/**
 * The order a collection's records are listed in: by their last change,
 * their title, or a field (by ID), or the order editors drag them into
 * (`manual`), which has no direction.
 */
export interface DefaultOrder {
  by: 'manual' | 'updatedAt' | 'title' | (string & {})
  /** Absent for the manual order. */
  direction?: 'asc' | 'desc'
}

/** Field IDs that stand in for the parts of an empty SEO field. */
export interface SeoFallbacks {
  title: string | null
  description: string | null
  image: string | null
}

/** Every language of the project, or only the primary one. */
export type NewRecordLocales = 'all' | 'primary'

export type LocaleStatus = 'public' | 'hidden'

export interface Locale {
  code: string
  name: string
  status: LocaleStatus
}

/** Published records lacking required values in a language, as `locales.check` reports them. */
export interface LocaleCheck {
  code: string
  total: number
  models: { modelId: string; count: number; samples: string[] }[]
}

export interface Schema {
  hash: string
  locales: Locale[]
  models: Model[]
  /** The editorial menu, roles included, for those who manage the schema: see `menu/menu.ts`. */
  navigation?: Navigation
  /**
   * Fields whose values are being converted; their models refuse writes
   * meanwhile. A field of a block model is listed for the block, and again,
   * with `blockId`, for each model whose records hold the block.
   */
  converting: { modelId: string; fieldId: string; blockId?: string }[]
  /**
   * Models whose records a migration changed while it waits for an apply
   * (after one failed): they refuse writes until the changes are applied.
   */
  migrating: string[]
  /**
   * Field types the schema uses that no loaded package provides: their
   * fields are locked (not edited, not served) and can only be moved or deleted.
   */
  missingTypes: string[]
  /**
   * The package each field type outside the core comes from, by type name:
   * `pro` for Croon Pro, or an extension's name. Core types are not listed.
   */
  typeOrigins: Record<string, string>
  /** The field types that fit forms, which a form model may hold (a long text only when plain). */
  formTypes: string[]
  /** The field types allowed only in forms, such as Pro's file fields; other models never offer them. */
  formOnlyTypes: string[]
}

export interface SchemaStatus {
  environment: 'development' | 'staging' | 'production'
  schemaEditing: 'open' | 'locked'
  editable: boolean
  valid: boolean
  inSync: boolean
  /** `unknown` when no snapshot of the applied schema reads, and the files are the live schema. */
  baseline: 'known' | 'unknown'
  /** Production seeders not run here yet: pending even while the files are in sync. */
  seeders: number
}
