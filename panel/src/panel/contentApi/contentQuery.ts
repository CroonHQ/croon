import { apiFilter, optionsOf, type RecordFilter } from '../content/recordFilters'
import { relationModels } from '../content/relations'
import { fieldType } from '../schema/fieldTypes'
import { isContentKind } from '../schema/modelKinds'
import type { Field, FieldTypeName, Locale, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import type { QueryParameter } from './examples'

/**
 * A Content API query of one model as the API panel builds it: what each
 * control can choose, the queries to start from, and the parameters a site
 * sends. Pure, so the panel only renders it. It holds published content
 * only, in public languages: what a site's visitors can see.
 */
export interface ContentQuery {
  /** The language asked for, or empty for the primary one, which needs no parameter. */
  locale: string
  /** The fields to return, by API name; none means all of them. */
  fields: string[]
  filters: RecordFilter[]
  /** What it sorts by, or empty for the model's own order. */
  sort: string
  descending: boolean
  /** How many records, from 1 to `MAXIMUM_LIMIT`; a singleton ignores it. */
  limit: number
  /** The relation and block fields whose records come along, by API name. */
  include: string[]
  placeholders: boolean
}

/** A query to start from, named after what it does. */
export interface StartingQuery {
  kind: 'list' | 'filter' | 'sort' | 'slug'
  query: ContentQuery
  /** The field it filters or sorts by, to name it. */
  field?: Field
}

/** The most records the Content API returns at once. */
export const MAXIMUM_LIMIT = 100

/** A slug the query by slug looks up; any slug of the model works in its place. */
const SAMPLE_SLUG = 'hello-world'

const DEFAULT_LIMIT = 10

/** The dates of a record the Content API sorts by. */
export const SORT_DATES = ['publishedAt', 'firstPublishedAt', 'updatedAt', 'createdAt'] as const

/** The order editors gave the records, in a model with a manual order. */
export const SORT_POSITION = 'position'

/** Field types that hold or point at others, so their values give no useful order. */
const UNORDERED: readonly FieldTypeName[] = [
  'multiSelect',
  'relation',
  'relations',
  'link',
  'media',
  'gallery',
]

/** The public languages that need a parameter: all but the primary one, which comes first. */
export function otherPublicLocales(locales: readonly Locale[]): Locale[] {
  return locales.slice(1).filter((locale) => locale.status === 'public')
}

/** The fields the Content API serves: a field whose type is missing is not. */
export function servedFields(model: Model): Field[] {
  const { isLocked } = useSchema()

  return model.fields.filter((field) => !isLocked(field))
}

/** The fields a list can sort by; one named like a record's date sorts by the date instead. */
export function sortableFields(model: Model): Field[] {
  const taken: readonly string[] = [
    ...SORT_DATES,
    ...(hasManualOrder(model) ? [SORT_POSITION] : []),
  ]

  return servedFields(model).filter(
    (field) =>
      fieldType(field.type).indexed &&
      !UNORDERED.includes(field.type) &&
      !taken.includes(field.apiKey),
  )
}

export function hasManualOrder(model: Model): boolean {
  return model.defaultOrder?.by === 'manual'
}

/** The fields `include` takes: relations, and the fields that hold blocks. */
export function includableFields(model: Model): Field[] {
  return servedFields(model).filter((field) => {
    const { blockSetting } = fieldType(field.type)
    const blocks = blockSetting ? field.settings[blockSetting] : undefined

    return (
      (['relation', 'relations'].includes(field.type) && relationModels(field).length > 0) ||
      (Array.isArray(blocks) && blocks.length > 0)
    )
  })
}

/** Whether a query can return images: its own, or those of its blocks and related records. */
export function servesImages(model: Model): boolean {
  return (
    model.fields.some((field) => field.type === 'media' || field.type === 'gallery') ||
    includableFields(model).length > 0
  )
}

/**
 * The queries to start from: a collection lists its published records,
 * filters by a field, sorts in a language (the first public one besides the
 * primary, when there is one), and finds a record by its slug when it has a
 * slug field; a singleton only reads its record. Blocks are not served on
 * their own, and forms never are, so they have none.
 */
export function startingQueries(model: Model, locales: readonly Locale[]): StartingQuery[] {
  if (!isContentKind(model.kind)) return []

  const list: ContentQuery = {
    locale: '',
    fields: [],
    filters: [],
    sort: '',
    descending: false,
    limit: DEFAULT_LIMIT,
    include: [],
    placeholders: false,
  }

  if (model.kind === 'singleton') return [{ kind: 'list', query: list }]

  const filter = startingFilter(model)
  const title = titleField(model)
  const slug = model.fields.find((field) => field.type === 'slug')
  const starts: StartingQuery[] = [{ kind: 'list', query: list }]

  if (filter) {
    starts.push({
      kind: 'filter',
      field: filter.field,
      query: { ...list, filters: [filter.filter] },
    })
  }

  starts.push({
    kind: 'sort',
    field: title,
    query: {
      ...list,
      locale: otherPublicLocales(locales)[0]?.code ?? '',
      sort: title?.apiKey ?? 'publishedAt',
      descending: title === undefined,
    },
  })

  if (slug) {
    starts.push({
      kind: 'slug',
      field: slug,
      query: {
        ...list,
        filters: [{ key: slug.apiKey, operator: 'is', value: SAMPLE_SLUG }],
        limit: 1,
      },
    })
  }

  return starts
}

/**
 * The parameters a site sends for `query`, days read in `timeZone`. What
 * the model or the project no longer has is left out, and so are the relations of fields
 * the query does not return and everything only a list takes in a singleton.
 */
export function queryParameters(
  query: ContentQuery,
  model: Model,
  locales: readonly Locale[],
  timeZone: string,
): QueryParameter[] {
  const locale = otherPublicLocales(locales).find(({ code }) => code === query.locale)?.code ?? ''
  const fields = apiKeys(servedFields(model), query.fields)
  const include = apiKeys(includableFields(model), query.include).filter(
    (name) => fields.length === 0 || fields.includes(name),
  )

  return [
    ...(model.kind === 'singleton' ? [] : listParameters(query, model, timeZone)),
    ...parameter('locale', locale),
    ...parameter('fields', fields.join(',')),
    ...parameter('include', include.join(',')),
    ...parameter('placeholders', query.placeholders ? 'true' : ''),
  ]
}

function listParameters(query: ContentQuery, model: Model, timeZone: string): QueryParameter[] {
  const filters = Object.entries(apiFilter(query.filters, model, timeZone)).flatMap(
    ([name, condition]) =>
      Object.entries(condition).map(([operator, value]): QueryParameter => {
        // One value is an equality, which the API takes without an operator.
        const equals = operator === 'eq' || (operator === 'in' && !value.includes(','))

        return [`filter[${name}]${equals ? '' : `[${operator}]`}`, value]
      }),
  )
  const sorts = [
    ...SORT_DATES,
    ...(hasManualOrder(model) ? [SORT_POSITION] : []),
    ...sortableFields(model).map((field) => field.apiKey),
  ]

  return [
    ...filters,
    ...parameter(
      'sort',
      sorts.includes(query.sort) ? `${query.descending ? '-' : ''}${query.sort}` : '',
    ),
    ['limit', String(query.limit)],
  ]
}

/** A parameter, or none when it has no value: the Content API refuses empty ones. */
function parameter(name: string, value: string): QueryParameter[] {
  return value === '' ? [] : [[name, value]]
}

/** The names of `chosen` that `fields` has, in the model's order. */
function apiKeys(fields: readonly Field[], chosen: readonly string[]): string[] {
  return fields.map((field) => field.apiKey).filter((name) => chosen.includes(name))
}

/** The model's title field when it can sort, or else its first text field. */
function titleField(model: Model): Field | undefined {
  const sortable = sortableFields(model)

  return (
    sortable.find((field) => field.id === model.titleField) ??
    sortable.find((field) => field.type === 'text')
  )
}

/** A filter to start from: a select's first option, or else a boolean being true. */
function startingFilter(model: Model): { field: Field; filter: RecordFilter } | undefined {
  for (const field of model.fields) {
    const option = field.type === 'select' ? firstOption(field) : undefined

    if (option !== undefined) {
      return { field, filter: { key: field.apiKey, operator: 'anyOf', value: option } }
    }
  }

  const boolean = model.fields.find((field) => field.type === 'boolean')

  return boolean && { field: boolean, filter: { key: boolean.apiKey, operator: 'true', value: '' } }
}

function firstOption(field: Field): string | undefined {
  return optionsOf(field).find((option) => option.value !== '')?.value
}
