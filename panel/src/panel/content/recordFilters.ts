import type { LocationQuery, LocationQueryRaw } from 'vue-router'
import { zonedInputToUtc } from '../../shared/dates'
import type { Field, Model, SelectOption } from '../schema/types'
import { relationModels } from './relations'

/**
 * Filters a person adds to a record list to find records, kept in the page
 * address (`?filter[price][between]=10,20&filter[status][is]=draft`) so a
 * reload or a shared link keeps them, and sent to `records.list` as its
 * `filter`. They only narrow the person's own view: they never change the
 * model or what sites receive. Each filter names a field by API name, or
 * the record's status, creation, last change, or whether it is sample
 * content; an operator that fits its kind; and a text value (several
 * comma-separated, or none). All of them apply together, one per field or
 * record property.
 */

/** What a filter compares, which decides its operators and value control. */
export type FilterKind =
  | 'status'
  | 'sample'
  | 'recordDate'
  | 'text'
  | 'number'
  | 'boolean'
  | 'select'
  | 'multiSelect'
  | 'date'
  | 'relation'
  | 'relations'
  | 'media'

export type FilterOperator =
  | 'is'
  | 'contains'
  | 'empty'
  | 'filled'
  | 'gt'
  | 'lt'
  | 'between'
  | 'before'
  | 'after'
  | 'true'
  | 'false'
  | 'yes'
  | 'no'
  | 'anyOf'
  | 'includesAny'
  | 'includes'
  | 'has'
  | 'hasNone'

/** One filter: what it compares, how, and with what (`''` when the operator takes no value). */
export interface RecordFilter {
  key: string
  operator: FilterOperator
  value: string
}

/** Something a list can be filtered by: a record property or a field. */
export interface FilterTarget {
  key: string
  kind: FilterKind
  field?: Field
}

/** The record statuses a filter can ask for. */
export const FILTER_STATUSES = ['draft', 'published', 'changed'] as const

/** The keys of the record's own properties, which come before the fields. */
export const STATUS_KEY = 'status'
export const SAMPLE_KEY = 'sample'
const RECORD_DATES = ['createdAt', 'updatedAt'] as const

const OPERATORS: Record<FilterKind, FilterOperator[]> = {
  status: ['is'],
  sample: ['yes', 'no'],
  recordDate: ['before', 'after', 'between'],
  text: ['is', 'contains', 'empty', 'filled'],
  number: ['is', 'gt', 'lt', 'between', 'empty'],
  boolean: ['true', 'false'],
  select: ['anyOf'],
  multiSelect: ['includesAny'],
  date: ['before', 'after', 'between', 'empty'],
  relation: ['is', 'empty'],
  relations: ['includes', 'empty'],
  media: ['has', 'hasNone'],
}

/**
 * The kind of filter a field takes, or null when its values cannot be
 * filtered: those the server does not index (long text, JSON, locations,
 * blocks, SEO), the types of packages, colours, and links that cannot
 * point at records.
 */
export function filterKindOf(field: Field): FilterKind | null {
  switch (field.type) {
    case 'text':
    case 'slug':
    case 'email':
    case 'url':
      return 'text'
    case 'number':
      return 'number'
    case 'boolean':
      return 'boolean'
    case 'select':
      return 'select'
    case 'multiSelect':
      return 'multiSelect'
    case 'relations':
      return 'relations'
    case 'dateTime':
      return 'date'
    case 'relation':
      return 'relation'
    case 'link':
      return relationModels(field).length > 0 ? 'relation' : null
    case 'media':
    case 'gallery':
      return 'media'
    default:
      return null
  }
}

/**
 * What the list of `model` can be filtered by, in the order the filter
 * dialog offers it. A field named `sample` is filtered in place of
 * whether records are samples, as the server reads it.
 */
export function filterTargets(model: Pick<Model, 'fields'>): FilterTarget[] {
  const fields = model.fields.flatMap((field): FilterTarget[] => {
    const kind = filterKindOf(field)

    return kind ? [{ key: field.apiKey, kind, field }] : []
  })

  return [
    { key: STATUS_KEY, kind: 'status' },
    ...(model.fields.some((field) => field.apiKey === SAMPLE_KEY)
      ? []
      : [{ key: SAMPLE_KEY, kind: 'sample' } as const]),
    ...RECORD_DATES.map((key): FilterTarget => ({ key, kind: 'recordDate' })),
    // A field named like a record date is filtered as the date, as the server reads it.
    ...fields.filter((target) => !(RECORD_DATES as readonly string[]).includes(target.key)),
  ]
}

/** The operators a kind of filter offers, the first one chosen by default. */
export function operatorsFor(kind: FilterKind): FilterOperator[] {
  return OPERATORS[kind]
}

/** How many values an operator takes: none, one, two (a range), or any number. */
export function valueCountOf(operator: FilterOperator): 'none' | 'one' | 'two' | 'many' {
  switch (operator) {
    case 'empty':
    case 'filled':
    case 'true':
    case 'false':
    case 'yes':
    case 'no':
    case 'has':
    case 'hasNone':
      return 'none'
    case 'between':
      return 'two'
    case 'anyOf':
    case 'includesAny':
      return 'many'
    default:
      return 'one'
  }
}

/** The options of a select or multi-select field. */
export function optionsOf(field: Field | undefined): SelectOption[] {
  const options = field?.settings.options

  return Array.isArray(options) ? (options as SelectOption[]) : []
}

const DAY = /^\d{4}-\d{2}-\d{2}$/
const RECORD_ID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/

function isDay(value: string): boolean {
  return DAY.test(value) && new Date(`${value}T00:00:00Z`).toISOString().startsWith(value)
}

/** Whether one value fits what `target` compares. */
function validValue(target: FilterTarget, value: string): boolean {
  switch (target.kind) {
    case 'status':
      return (FILTER_STATUSES as readonly string[]).includes(value)
    case 'recordDate':
    case 'date':
      return isDay(value)
    case 'number':
      return value.trim() !== '' && Number.isFinite(Number(value))
    case 'select':
    case 'multiSelect':
      return optionsOf(target.field).some((option) => option.value === value)
    case 'relation':
    case 'relations':
      return RECORD_ID.test(value)
    default:
      return value.trim() !== ''
  }
}

/** Whether `filter` is complete for `target`: an operator it offers, with the values that operator takes. */
export function isComplete(filter: RecordFilter, target: FilterTarget): boolean {
  if (filter.key !== target.key || !operatorsFor(target.kind).includes(filter.operator))
    return false

  const count = valueCountOf(filter.operator)

  if (count === 'none') return filter.value === ''
  if (count === 'one') return validValue(target, filter.value)

  const values = filter.value.split(',')

  return (
    (count === 'many' || values.length === 2) && values.every((value) => validValue(target, value))
  )
}

const FILTER_PARAMETER = /^filter\[([^\]]+)\]\[([A-Za-z]+)\]$/

/**
 * The filters a page address asks for, those that fit `model`; anything
 * else is left out, so an old or edited link shows the list with the
 * filters that still apply instead of failing.
 */
export function filtersFrom(query: LocationQuery, model: Pick<Model, 'fields'>): RecordFilter[] {
  const targets = new Map(filterTargets(model).map((target) => [target.key, target]))
  const filters = new Map<string, RecordFilter>()

  for (const [name, raw] of Object.entries(query)) {
    const match = FILTER_PARAMETER.exec(name)
    const text = Array.isArray(raw) ? raw[0] : raw
    const target = match ? targets.get(match[1] ?? '') : undefined

    if (!match || !target) continue

    const filter = { key: target.key, operator: match[2] as FilterOperator, value: text ?? '' }

    if (isComplete(filter, target)) filters.set(filter.key, filter)
  }

  return [...filters.values()]
}

/** `query` with `filters` instead of the filters it had, the rest kept. */
export function withFilters(
  query: LocationQuery,
  filters: readonly RecordFilter[],
): LocationQueryRaw {
  const next: LocationQueryRaw = Object.fromEntries(
    Object.entries(query).filter(([name]) => !name.startsWith('filter[')),
  )

  for (const filter of filters) {
    next[`filter[${filter.key}][${filter.operator}]`] = filter.value
  }

  return next
}

/** `filters` with `filter` added, in place of any filter of the same key. */
export function addFilter(filters: readonly RecordFilter[], filter: RecordFilter): RecordFilter[] {
  const index = filters.findIndex((item) => item.key === filter.key)

  return index < 0
    ? [...filters, filter]
    : filters.map((item, place) => (place === index ? filter : item))
}

/** The page address of a record list that shows only its sample records. */
export const SAMPLES_QUERY: LocationQueryRaw = withFilters({}, [
  { key: SAMPLE_KEY, operator: 'yes', value: '' },
])

/** The day after `day` (`YYYY-MM-DD`). */
function nextDay(day: string): string {
  const date = new Date(`${day}T00:00:00Z`)

  date.setUTCDate(date.getUTCDate() + 1)

  return date.toISOString().slice(0, 10)
}

/** The first and last second of `day` in `timeZone`, as UTC instants. */
function dayBounds(day: string, timeZone: string): [string, string] {
  const start = zonedInputToUtc(`${day}T00:00`, timeZone) ?? `${day}T00:00:00Z`
  const next = zonedInputToUtc(`${nextDay(day)}T00:00`, timeZone) ?? `${nextDay(day)}T00:00:00Z`
  const last = new Date(new Date(next).getTime() - 1000).toISOString().slice(0, 19)

  return [start, `${last}Z`]
}

/**
 * A day filter as the server compares it. Days of calendar dates compare
 * as written; moments (record dates, and dates with a time) fall on a day
 * in the person's time zone, so "after the 31st" starts at midnight there.
 */
function dayCondition(
  filter: RecordFilter,
  moments: boolean,
  timeZone: string,
): Record<string, string> {
  const [from = '', to = ''] = filter.value.split(',')

  if (!moments) {
    if (filter.operator === 'before') return { lt: from }
    if (filter.operator === 'after') return { gt: from }

    return { between: `${from},${to}` }
  }

  if (filter.operator === 'before') return { lt: dayBounds(from, timeZone)[0] }
  if (filter.operator === 'after') return { gt: dayBounds(from, timeZone)[1] }

  return { between: `${dayBounds(from, timeZone)[0]},${dayBounds(to, timeZone)[1]}` }
}

/** One filter as `records.list` takes it. */
function condition(
  filter: RecordFilter,
  target: FilterTarget,
  timeZone: string,
): Record<string, string> {
  switch (filter.operator) {
    case 'empty':
    case 'hasNone':
      return { exists: 'false' }
    case 'filled':
    case 'has':
      return { exists: 'true' }
    case 'true':
    case 'false':
      return { eq: filter.operator }
    case 'yes':
      return { eq: 'true' }
    case 'no':
      return { eq: 'false' }
    case 'anyOf':
    case 'includesAny':
      return { in: filter.value }
    case 'contains':
    case 'gt':
    case 'lt':
      return { [filter.operator]: filter.value }
    case 'is':
    case 'includes':
      return { eq: filter.value }
  }

  if (target.kind === 'number') return { between: filter.value }

  const moments = target.kind === 'recordDate' || target.field?.settings.includeTime !== false

  return dayCondition(filter, moments, timeZone)
}

/**
 * The `filter` input of `records.list` for `filters` on `model`, days read
 * in `timeZone`; filters that no longer fit the model are left out.
 */
export function apiFilter(
  filters: readonly RecordFilter[],
  model: Pick<Model, 'fields'>,
  timeZone: string,
): Record<string, Record<string, string>> {
  const targets = new Map(filterTargets(model).map((target) => [target.key, target]))
  const input: Record<string, Record<string, string>> = {}

  for (const filter of filters) {
    const target = targets.get(filter.key)

    if (target && isComplete(filter, target))
      input[filter.key] = condition(filter, target, timeZone)
  }

  return input
}
