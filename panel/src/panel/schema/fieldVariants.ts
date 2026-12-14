import {
  AlignLeft,
  AtSign,
  Braces,
  Calendar,
  CalendarClock,
  CircleDot,
  CodeXml,
  Globe,
  Hash,
  Image,
  Images,
  Layers,
  Link,
  Link2,
  ListChecks,
  MapPin,
  Rows3,
  SearchCheck,
  Square,
  Palette,
  Percent,
  PilcrowLeft,
  ToggleLeft,
  Type,
} from '@lucide/vue'
import type { Component } from 'vue'
import { matchesSearch } from '../../shared/search'
import { registries } from '../registries'
import { fieldType } from './fieldTypes'
import type { FieldTypeName, ModelKind } from './types'

/**
 * Families group the variants in the type picker and share a color
 * (`--color-type-<color>`): the core's, or one a package adds.
 */
export type FieldFamilyName =
  'text' | 'number' | 'choice' | 'date' | 'links' | 'media' | 'blocks' | 'other' | (string & {})

export type FieldFamilyColor =
  'blue' | 'green' | 'amber' | 'pink' | 'violet' | 'orange' | 'indigo' | 'cyan'

/**
 * One way to create a field: a type with preset settings. Its label and
 * description are the strings `<messages>.label` and `<messages>.hint`:
 * the core's are in the locale files (`panel.fieldVariants.<name>`), and a
 * package's under its own key.
 */
export interface FieldVariant {
  name: string
  family: FieldFamilyName
  type: FieldTypeName
  /** Settings the variant fixes; the field starts with them. */
  settings: Record<string, unknown>
  icon: Component
  /** Where its label and description are, for a package's variant (`pro.fieldVariants.<name>`). */
  messages?: string
}

/** A family of the type picker; its variants register on their own. */
export interface FieldFamilyEntry {
  name: FieldFamilyName
  color: FieldFamilyColor
}

/** A family with its variants, as the type picker shows it. */
export interface FieldFamily extends FieldFamilyEntry {
  variants: FieldVariant[]
}

function variants(
  family: FieldFamilyName,
  list: [name: string, type: FieldTypeName, icon: Component, settings?: Record<string, unknown>][],
): FieldVariant[] {
  return list.map(([name, type, icon, settings = {}]) => ({ name, family, type, settings, icon }))
}

/** The core's families of the type picker with their variants, in order; the core registers them (`core.ts`). */
export const CORE_FIELD_FAMILIES: FieldFamily[] = [
  {
    name: 'text',
    color: 'blue',
    variants: variants('text', [
      ['singleLine', 'text', Type],
      ['longText', 'longText', AlignLeft, { format: 'plain' }],
      ['markdown', 'longText', PilcrowLeft, { format: 'markdown' }],
      ['html', 'longText', CodeXml, { format: 'html' }],
      ['slug', 'slug', Link],
    ]),
  },
  {
    name: 'number',
    color: 'green',
    variants: variants('number', [
      ['integer', 'number', Hash, { integer: true }],
      ['decimal', 'number', Percent, { integer: false }],
    ]),
  },
  {
    name: 'choice',
    color: 'amber',
    variants: variants('choice', [
      ['boolean', 'boolean', ToggleLeft],
      ['select', 'select', CircleDot],
      ['multiSelect', 'multiSelect', ListChecks],
    ]),
  },
  {
    name: 'date',
    color: 'pink',
    variants: variants('date', [
      ['date', 'dateTime', Calendar, { includeTime: false }],
      ['dateTime', 'dateTime', CalendarClock, { includeTime: true }],
    ]),
  },
  {
    name: 'links',
    color: 'violet',
    variants: variants('links', [
      ['relation', 'relation', Link2],
      ['relations', 'relations', Layers],
      ['link', 'link', Link],
      ['url', 'url', Globe],
      ['email', 'email', AtSign],
    ]),
  },
  {
    name: 'media',
    color: 'orange',
    variants: variants('media', [
      ['media', 'media', Image],
      ['gallery', 'gallery', Images],
    ]),
  },
  {
    name: 'blocks',
    color: 'indigo',
    variants: variants('blocks', [
      ['modularContent', 'blocks', Rows3],
      ['singleBlock', 'blocks', Square, { single: true, max: 1 }],
    ]),
  },
  {
    name: 'other',
    color: 'cyan',
    variants: variants('other', [
      ['color', 'color', Palette],
      ['location', 'location', MapPin],
      ['json', 'json', Braces],
      ['seo', 'seo', SearchCheck],
    ]),
  },
]

/** The type picker of the field dialog: the registered families, in order, each with its variants. */
export function fieldFamilies(): FieldFamily[] {
  return registries.fieldFamilies.all().map((family) => ({
    ...family,
    variants: fieldVariants().filter((variant) => variant.family === family.name),
  }))
}

/** Every registered variant, in the order they registered. */
export function fieldVariants(): readonly FieldVariant[] {
  return registries.fieldVariants.all()
}

/** The field types that fit forms, and those allowed only there, as the schema lists them. */
export interface FormTypeLists {
  formTypes: readonly string[]
  formOnlyTypes: readonly string[]
}

/**
 * The variants a model of `kind` offers: block models leave out SEO, which
 * describes a record's page (the server refuses it there); form models
 * offer only the types that fit forms (`formTypes`), with the settings
 * that do (a plain long text, not Markdown or HTML); and only form models
 * offer the types allowed only there (`formOnlyTypes`, such as Pro's file
 * fields).
 */
export function variantsFor(
  kind: ModelKind,
  { formTypes, formOnlyTypes }: FormTypeLists = { formTypes: [], formOnlyTypes: [] },
): readonly FieldVariant[] {
  if (kind === 'form') {
    return fieldVariants().filter(
      (variant) =>
        formTypes.includes(variant.type) &&
        (fieldType(variant.type).fitsForms?.(variant.settings) ?? true),
    )
  }

  const offered = fieldVariants().filter((variant) => !formOnlyTypes.includes(variant.type))

  return kind === 'block' ? offered.filter((variant) => variant.type !== 'seo') : offered
}

/**
 * The variant an existing field was made with: of its type, the one whose
 * preset settings it has, the most specific first (a long text without a
 * format is plain).
 */
export function variantOf(type: FieldTypeName, settings: Record<string, unknown>): FieldVariant {
  const ofType = fieldVariants().filter((variant) => variant.type === type)
  const matching = ofType
    .filter((variant) =>
      Object.entries(variant.settings).every(([key, value]) => settings[key] === value),
    )
    .sort((a, b) => Object.keys(b.settings).length - Object.keys(a.settings).length)[0]

  return matching ?? ofType[0] ?? (fieldVariants()[0] as FieldVariant)
}

/**
 * The families with only the variants whose texts (`texts`: its label and
 * description in the panel's language) match `query`, without case or
 * accents; a family left without variants is left out.
 */
export function searchFamilies(
  families: readonly FieldFamily[],
  query: string,
  texts: (variant: FieldVariant) => string[],
): FieldFamily[] {
  return families
    .map((family) => ({
      ...family,
      variants: family.variants.filter((variant) => matchesSearch(query, texts(variant))),
    }))
    .filter((family) => family.variants.length > 0)
}

/** The translation key of a variant's label (`label`) or description (`hint`). */
export function variantText(variant: FieldVariant, text: 'label' | 'hint'): string {
  return `${variant.messages ?? `panel.fieldVariants.${variant.name}`}.${text}`
}

/** The color of a variant's family. */
export function familyColor(variant: FieldVariant): FieldFamilyColor {
  return registries.fieldFamilies.find(variant.family)?.color ?? 'blue'
}
