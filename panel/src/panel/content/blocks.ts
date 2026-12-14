import type { InjectionKey } from 'vue'
import { randomUuid } from '../../shared/uuid'
import { fieldType, startingValue } from '../schema/fieldTypes'
import type { BlockValue, Field, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'

/**
 * What the fields inside blocks need from the record form around them: its
 * errors, keyed by place (`sections.0.title`), and whether codes show.
 * The record form provides it, so blocks at any depth reach it.
 */
export interface BlockFormContext {
  /** Errors by key, as the admin API answers them. */
  errors(): Readonly<Record<string, string>>
  /** The translated error of a key, or undefined. */
  fieldError(key: string): string | undefined
  /** Whether fields show their API names. */
  showCodes(): boolean
}

export const blockFormKey: InjectionKey<BlockFormContext> = Symbol('blockForm')

/** Text field types whose value can sum up a block. */
const SUMMARY_TYPES = new Set(['text', 'longText', 'slug', 'email', 'url'])
const SUMMARY_LENGTH = 80

/** Whether a value has the shape of a block. */
export function isBlock(value: unknown): value is BlockValue {
  if (typeof value !== 'object' || value === null) return false

  const block = value as Record<string, unknown>

  return (
    typeof block.id === 'string' &&
    typeof block.type === 'string' &&
    typeof block.values === 'object' &&
    block.values !== null &&
    !Array.isArray(block.values)
  )
}

/** The blocks of a modular content value; anything else holds none. */
export function blocksOf(value: unknown): BlockValue[] {
  return Array.isArray(value) ? value.filter(isBlock) : []
}

/** The IDs of the models a field holds blocks of, in the order its settings list them. */
export function blockModelIds(field: Pick<Field, 'type' | 'settings'>): string[] {
  const setting = fieldType(field.type).blockSetting
  const ids = setting === undefined ? undefined : field.settings[setting]

  return Array.isArray(ids) ? ids.filter((id): id is string => typeof id === 'string') : []
}

/**
 * A new block of `model`, with the starting values of its fields (their
 * defaults, or no for a yes or no); a field whose type is missing is locked
 * and gets none.
 */
export function newBlock(model: Model, id: string = randomUuid()): BlockValue {
  const { isLocked } = useSchema()
  const values = Object.fromEntries(
    model.fields
      .filter((field) => !isLocked(field))
      .map((field) => [field.apiKey, startingValue(field)] as const)
      .filter(([, value]) => value !== null && value !== undefined)
      .map(([apiKey, value]) => [apiKey, copyJson(value)]),
  )

  return { id, type: model.id, values }
}

/** A copy of a block, with its own ID; blocks inside it keep theirs, which only need to differ among siblings. */
export function duplicateBlock(block: BlockValue, id: string = randomUuid()): BlockValue {
  return { ...copyJson(block), id }
}

/**
 * A deep copy of a value through JSON, the shape content is stored in.
 * Values in a form or the schema can be Vue's reactive or read-only
 * proxies, which `structuredClone` refuses.
 */
function copyJson<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

/**
 * A line that tells a block from its siblings: the first text among its
 * values, in the order of its model's fields, without markup and cut to a
 * readable length; empty when it has none.
 */
export function blockSummary(block: BlockValue, model: Model | undefined): string {
  for (const field of model?.fields ?? []) {
    const value = block.values[field.apiKey]

    if (!SUMMARY_TYPES.has(field.type) || typeof value !== 'string') continue

    const text = value
      .replace(/<[^>]*>/g, ' ')
      .replace(/\s+/g, ' ')
      .trim()

    if (text !== '') {
      return text.length > SUMMARY_LENGTH ? `${text.slice(0, SUMMARY_LENGTH - 1)}…` : text
    }
  }

  return ''
}

/** Whether an error key is at `path` or inside it. */
export function isKeyInside(key: string, path: string): boolean {
  return key === path || key.startsWith(`${path}.`)
}

/** Whether any error key is at `path` or inside it, such as an error inside a collapsed block. */
export function hasErrorsInside(errors: Readonly<Record<string, string>>, path: string): boolean {
  return Object.keys(errors).some((key) => isKeyInside(key, path))
}
