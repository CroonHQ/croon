import { fieldType } from '../schema/fieldTypes'
import { isContentKind } from '../schema/modelKinds'
import type { Field, FieldTypeName, Locale, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import type { CodeLanguage } from './codeLanguage'

/**
 * Copy-ready Content API examples for one model, built from its own fields
 * and API names (see https://croon.dev/docs/content-api): what each example asks for, and
 * its code in each format. Pure, so the panel only renders what it returns.
 */

/** What an example shows: for a singleton, only its record. */
export type ExampleKind = 'list' | 'filter' | 'sort' | 'slug' | 'singleton'

export const EXAMPLE_FORMATS = [
  'curl',
  'fetch',
  'vue',
  'react',
  'svelte',
  'angular',
  'next',
  'astro',
  'nuxt',
  'sveltekit',
] as const

export type ExampleFormat = (typeof EXAMPLE_FORMATS)[number]

/** The language each format's code is written in, to highlight it. */
export const EXAMPLE_LANGUAGES: Record<ExampleFormat, CodeLanguage> = {
  curl: 'shell',
  fetch: 'javascript',
  vue: 'vue',
  react: 'tsx',
  svelte: 'svelte',
  angular: 'typescript',
  next: 'tsx',
  astro: 'astro',
  nuxt: 'typescript',
  sveltekit: 'typescript',
}

/** Formats that run in the browser, where a content token must never go. */
const BROWSER_FORMATS: readonly ExampleFormat[] = ['vue', 'react', 'svelte', 'angular']

/**
 * Whether `format` has code for `model`: browser apps read only public
 * models, so they have none for the others, which a server reads instead.
 */
export function hasCode(model: Model, format: ExampleFormat): boolean {
  return model.publicRead || !BROWSER_FORMATS.includes(format)
}

/** One query parameter as the Content API takes it, such as `['filter[slug]', 'hello-world']`. */
export type QueryParameter = readonly [name: string, value: string]

export interface ApiExample {
  kind: ExampleKind
  parameters: QueryParameter[]
  /** The field the example filters or sorts by, to name it in its description. */
  field?: Field
  /** The language it asks for, when it asks for one. */
  locale?: string
}

/** The environment variable that holds a content token on the site's server. */
export const TOKEN_VARIABLE = 'CROON_CONTENT_TOKEN'

/** The Nuxt runtime config key that keeps the token on the server side. */
const NUXT_TOKEN_KEY = 'croonContentToken'

/** The variable Nuxt reads that key from at runtime. */
const NUXT_TOKEN_VARIABLE = 'NUXT_CROON_CONTENT_TOKEN'

/** A slug the slug example looks up; any slug of the model works in its place. */
export const SAMPLE_SLUG = 'hello-world'

/** Field types the Content API cannot filter or sort by. */

/** Field types that sort by one value, unlike the lists of multi-selects, relations, and galleries. */
const SORTABLE: readonly FieldTypeName[] = [
  'text',
  'number',
  'boolean',
  'dateTime',
  'select',
  'url',
  'email',
  'slug',
  'color',
]

const PAGE_SIZE = '10'

/** The model's title field when it can sort, or else its first text field. */
function titleField(model: Model): Field | undefined {
  const chosen = model.fields.find((field) => field.id === model.titleField)

  return chosen && SORTABLE.includes(chosen.type)
    ? chosen
    : model.fields.find((field) => field.type === 'text')
}

/**
 * The filter example: equal to a select's first option, or a boolean
 * being true, or else the first field that can be filtered having a value.
 */
function filterExample(model: Model): ApiExample | undefined {
  const select = model.fields.find(
    (field) => field.type === 'select' && firstOption(field) !== undefined,
  )

  if (select) {
    return {
      kind: 'filter',
      field: select,
      parameters: [[`filter[${select.apiKey}]`, firstOption(select) ?? '']],
    }
  }

  const boolean = model.fields.find((field) => field.type === 'boolean')

  if (boolean) {
    return { kind: 'filter', field: boolean, parameters: [[`filter[${boolean.apiKey}]`, 'true']] }
  }

  // A field whose type is missing is not served, so it cannot be filtered by.
  const { isLocked } = useSchema()
  const indexed = model.fields.find((field) => fieldType(field.type).indexed && !isLocked(field))

  return indexed
    ? {
        kind: 'filter',
        field: indexed,
        parameters: [[`filter[${indexed.apiKey}][exists]`, 'true']],
      }
    : undefined
}

function firstOption(field: Field): string | undefined {
  const options = field.settings.options

  if (!Array.isArray(options)) return undefined

  const value: unknown = (options[0] as { value?: unknown } | undefined)?.value

  return typeof value === 'string' && value !== '' ? value : undefined
}

/**
 * The examples of a model: a collection lists its published records a
 * page at a time, filters by a field, sorts in a language (the first
 * public one besides the primary, or the primary; none without a public
 * one), and finds a record by its slug when it has a slug field; a
 * singleton only gets its record.
 * Blocks are not served on their own, and forms never are, so they have none.
 */
export function apiExamples(model: Model, locales: readonly Locale[]): ApiExample[] {
  if (!isContentKind(model.kind)) return []
  if (model.kind === 'singleton') return [{ kind: 'singleton', parameters: [] }]

  const examples: ApiExample[] = [
    {
      kind: 'list',
      parameters: [
        ['limit', PAGE_SIZE],
        ['offset', '0'],
      ],
    },
  ]
  const filter = filterExample(model)

  if (filter) examples.push(filter)

  const title = titleField(model)
  const publicLocales = locales.filter((locale) => locale.status === 'public')
  // Hidden languages are read only in previews, which sites' examples never are.
  const locale = (publicLocales[1] ?? publicLocales[0])?.code

  examples.push({
    kind: 'sort',
    field: title,
    locale,
    parameters: [
      ['sort', title ? title.apiKey : '-publishedAt'],
      ...(locale ? [['locale', locale] as const] : []),
      ['limit', PAGE_SIZE],
    ],
  })

  const slug = model.fields.find((field) => field.type === 'slug')

  if (slug) {
    examples.push({
      kind: 'slug',
      field: slug,
      parameters: [
        [`filter[${slug.apiKey}]`, SAMPLE_SLUG],
        ['limit', '1'],
      ],
    })
  }

  return examples
}

/** The parameters as a query string, without `?`, as `contentApi.query` takes it. */
export function queryString(parameters: readonly QueryParameter[]): string {
  return new URLSearchParams(parameters.map(([name, value]) => [name, value])).toString()
}

/** The Content API address of a model on the installation at `baseUrl` (no trailing slash). */
export function endpoint(baseUrl: string, model: Model): string {
  return `${baseUrl}/api/content/${model.apiKey}`
}

/**
 * The example's code in `format`, for the installation at `baseUrl`, or
 * null for a browser format on a model that is not public (`hasCode()`).
 * Models that are not public send a content token from the site's server:
 * the shell's environment, Node's `process.env` (in a Next.js server
 * component too), a server secret of `astro:env` in Astro, SvelteKit's
 * private variables in a server `load`, or Nuxt's server-side runtime
 * config behind a server route.
 */
export function exampleCode(
  example: ApiExample,
  model: Model,
  format: ExampleFormat,
  baseUrl: string,
): string | null {
  if (!hasCode(model, format)) return null

  const url = endpoint(baseUrl, model)
  const token = !model.publicRead

  switch (format) {
    case 'curl':
      return curl(url, example.parameters, token)
    case 'fetch':
      return fetchCode(url, example.parameters, token ? 'process.env' : null)
    case 'vue':
      return vueComponent(url, example.parameters)
    case 'react':
      return reactComponent(url, example.parameters, model)
    case 'svelte':
      return svelteComponent(url, example.parameters)
    case 'angular':
      return angularComponent(url, example.parameters, model)
    case 'sveltekit':
      return svelteKitLoad(url, example.parameters, model, token)
    case 'next':
      return nextPage(url, example.parameters, model, token)
    case 'astro':
      return astroFrontmatter(url, example.parameters, token)
    case 'nuxt':
      return token
        ? nuxtServer(url, example.parameters, model)
        : nuxtPublic(url, example.parameters)
  }
}

function curl(url: string, parameters: readonly QueryParameter[], token: boolean): string {
  const lines = [
    parameters.length > 0 ? `curl -G ${shell(url)}` : `curl ${shell(url)}`,
    ...parameters.map(([name, value]) => `  --data-urlencode ${shell(`${name}=${value}`)}`),
    ...(token ? [`  -H "Authorization: Bearer $${TOKEN_VARIABLE}"`] : []),
  ]

  return lines.join(' \\\n')
}

/**
 * `fetch()` in plain JavaScript, with the token read from `environment`
 * when there is one (an empty one reads the imported variable itself), and
 * `options` (lines of the init object) added.
 */
function fetchCode(
  url: string,
  parameters: readonly QueryParameter[],
  environment: string | null,
  options: readonly string[] = [],
): string {
  const lines: string[] = []
  let address = string(url)

  if (parameters.length > 0) {
    lines.push('const params = new URLSearchParams({', ...entries(parameters, '  '), '})')
    address = `\`${url}?\${params}\``
  }

  const init = [
    ...(environment === null
      ? []
      : [
          `  headers: { Authorization: \`Bearer \${${environment ? `${environment}.` : ''}${TOKEN_VARIABLE}}\` },`,
        ]),
    ...options,
  ]

  lines.push(
    init.length > 0
      ? [`const response = await fetch(${address}, {`, ...init, '})'].join('\n')
      : `const response = await fetch(${address})`,
  )
  lines.push(
    'if (!response.ok) throw new Error(`HTTP ${response.status}`)',
    'const { data } = await response.json()',
  )

  return lines.join('\n')
}

/**
 * Astro frontmatter. The token is a server secret of `astro:env`, declared in
 * `astro.config.mjs` as the Astro recipe does, so it never ships to browsers.
 */
function astroFrontmatter(
  url: string,
  parameters: readonly QueryParameter[],
  token: boolean,
): string {
  return [
    '---',
    ...(token
      ? [
          "// A server secret declared in astro.config.mjs: see the Site guide's Astro recipe.",
          `import { ${TOKEN_VARIABLE} } from 'astro:env/server'`,
          '',
        ]
      : []),
    fetchCode(url, parameters, token ? '' : null),
    '---',
  ].join('\n')
}

/**
 * A Next.js (App Router) page: an async server component whose fetch
 * Next.js caches for a minute, so the token stays on the server.
 */
function nextPage(
  url: string,
  parameters: readonly QueryParameter[],
  model: Model,
  token: boolean,
): string {
  const body = fetchCode(url, parameters, token ? 'process.env' : null, [
    '  next: { revalidate: 60 },',
  ])

  return [
    `// app/${model.apiKey}/page.tsx: a server component`,
    'export default async function Page() {',
    ...body.split('\n').map((line) => `  ${line}`),
    '',
    '  return <pre>{JSON.stringify(data, null, 2)}</pre>',
    '}',
  ].join('\n')
}

/** The request's address: the URL, with its parameters built just before when there are any. */
function browserRequest(
  url: string,
  parameters: readonly QueryParameter[],
  indent: string,
): { setup: string[]; address: string } {
  if (parameters.length === 0) return { setup: [], address: string(url) }

  return {
    setup: [
      `${indent}const params = new URLSearchParams({`,
      ...entries(parameters, `${indent}  `),
      `${indent}})`,
    ],
    address: `\`${url}?\${params}\``,
  }
}

/** A Vue component that fetches in `onMounted`, for public models only. */
function vueComponent(url: string, parameters: readonly QueryParameter[]): string {
  const { setup, address } = browserRequest(url, parameters, '    ')

  return [
    '<script setup lang="ts">',
    "import { onMounted, ref } from 'vue'",
    '',
    'const data = ref<unknown>(null)',
    'const loading = ref(true)',
    'const error = ref<string | null>(null)',
    '',
    'onMounted(async () => {',
    '  try {',
    ...setup,
    `    const response = await fetch(${address})`,
    '    if (!response.ok) throw new Error(`HTTP ${response.status}`)',
    '    data.value = (await response.json()).data',
    '  } catch (caught) {',
    '    error.value = String(caught)',
    '  } finally {',
    '    loading.value = false',
    '  }',
    '})',
    '</script>',
    '',
    '<template>',
    '  <p v-if="loading">Loading…</p>',
    '  <p v-else-if="error">{{ error }}</p>',
    '  <pre v-else>{{ data }}</pre>',
    '</template>',
  ].join('\n')
}

/** A React component that fetches in `useEffect`, aborted on cleanup, for public models only. */
function reactComponent(url: string, parameters: readonly QueryParameter[], model: Model): string {
  const { setup, address } = browserRequest(url, parameters, '    ')
  const name = model.apiKey.charAt(0).toUpperCase() + model.apiKey.slice(1)

  return [
    "import { useEffect, useState } from 'react'",
    '',
    `export function ${name}() {`,
    '  const [data, setData] = useState<unknown>(null)',
    '  const [loading, setLoading] = useState(true)',
    '  const [error, setError] = useState<string | null>(null)',
    '',
    '  useEffect(() => {',
    '    const controller = new AbortController()',
    ...setup,
    '',
    `    fetch(${address}, { signal: controller.signal })`,
    '      .then((response) => {',
    '        if (!response.ok) throw new Error(`HTTP ${response.status}`)',
    '        return response.json()',
    '      })',
    '      .then((body) => setData(body.data))',
    '      .catch((caught) => {',
    '        if (!controller.signal.aborted) setError(String(caught))',
    '      })',
    '      .finally(() => {',
    '        if (!controller.signal.aborted) setLoading(false)',
    '      })',
    '',
    '    return () => controller.abort()',
    '  }, [])',
    '',
    '  if (loading) return <p>Loading…</p>',
    '  if (error) return <p>{error}</p>',
    '',
    '  return <pre>{JSON.stringify(data, null, 2)}</pre>',
    '}',
  ].join('\n')
}

/** A Svelte component that awaits the request in its markup, for public models only. */
function svelteComponent(url: string, parameters: readonly QueryParameter[]): string {
  const { setup, address } = browserRequest(url, parameters, '  ')

  return [
    '<script lang="ts">',
    ...setup,
    `  const request = fetch(${address}).then(async (response) => {`,
    '    if (!response.ok) throw new Error(`HTTP ${response.status}`)',
    '',
    '    return (await response.json()).data',
    '  })',
    '</script>',
    '',
    '{#await request}',
    '  <p>Loading…</p>',
    '{:then data}',
    '  <pre>{JSON.stringify(data, null, 2)}</pre>',
    '{:catch error}',
    '  <p>{error.message}</p>',
    '{/await}',
  ].join('\n')
}

/** An Angular component that reads through `httpResource`, for public models only. */
function angularComponent(
  url: string,
  parameters: readonly QueryParameter[],
  model: Model,
): string {
  const name = model.apiKey.charAt(0).toUpperCase() + model.apiKey.slice(1)
  const request =
    parameters.length > 0
      ? [
          '  protected readonly response = httpResource<{ data: unknown }>(() => ({',
          `    url: ${string(url)},`,
          '    params: {',
          ...entries(parameters, '      ', true),
          '    },',
          '  }))',
        ]
      : [`  protected readonly response = httpResource<{ data: unknown }>(() => ${string(url)})`]

  return [
    "import { JsonPipe } from '@angular/common'",
    "import { httpResource } from '@angular/common/http'",
    "import { Component } from '@angular/core'",
    '',
    '@Component({',
    `  selector: 'app-${model.apiKey.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`)}',`,
    '  imports: [JsonPipe],',
    '  template: `',
    '    @if (response.isLoading()) {',
    '      <p>Loading…</p>',
    '    } @else if (response.error()) {',
    '      <p>The records could not be loaded.</p>',
    '    } @else {',
    '      <pre>{{ response.value()?.data | json }}</pre>',
    '    }',
    '  `,',
    '})',
    `export class ${name} {`,
    ...request,
    '}',
  ].join('\n')
}

/** A SvelteKit server `load`, with the token declared as a private variable when it needs one. */
function svelteKitLoad(
  url: string,
  parameters: readonly QueryParameter[],
  model: Model,
  token: boolean,
): string {
  const options = token ? [`  headers: { Authorization: \`Bearer \${${TOKEN_VARIABLE}}\` },`] : []
  const body = fetchCode(url, parameters, null, options)

  return [
    ...(token
      ? [
          '// src/env.ts: variables are private unless they say otherwise',
          "import { defineEnvVars } from '@sveltejs/kit/env'",
          '',
          `export const variables = defineEnvVars({ ${TOKEN_VARIABLE}: {} })`,
          '',
        ]
      : []),
    `// src/routes/${model.apiKey}/+page.server.ts: runs on the server`,
    ...(token ? [`import { ${TOKEN_VARIABLE} } from '$app/env/private'`, ''] : []),
    'export async function load({ fetch }) {',
    ...body.split('\n').map((line) => `  ${line}`),
    '',
    '  return { data }',
    '}',
  ].join('\n')
}

function nuxtPublic(url: string, parameters: readonly QueryParameter[]): string {
  if (parameters.length === 0) return `const { data } = await useFetch(${string(url)})`

  return [
    `const { data } = await useFetch(${string(url)}, {`,
    '  query: {',
    ...entries(parameters, '    ', true),
    '  },',
    '})',
  ].join('\n')
}

/** A server route that adds the token from the runtime config, and the page that calls it. */
function nuxtServer(url: string, parameters: readonly QueryParameter[], model: Model): string {
  const route = `/api/${model.apiKey}`

  return [
    '// nuxt.config.ts: keys outside `public` stay on the server',
    'export default defineNuxtConfig({',
    `  runtimeConfig: { ${NUXT_TOKEN_KEY}: process.env.${TOKEN_VARIABLE} },`,
    '})',
    '',
    `// server${route}.get.ts: anyone who can reach the site can read this content through it`,
    'export default defineEventHandler((event) => {',
    `  // At runtime, ${NUXT_TOKEN_VARIABLE} overrides the value set at build time`,
    `  const { ${NUXT_TOKEN_KEY} } = useRuntimeConfig(event)`,
    '',
    `  return $fetch(${string(url)}, {`,
    ...(parameters.length > 0
      ? ['    query: {', ...entries(parameters, '      ', true), '    },']
      : []),
    `    headers: { Authorization: \`Bearer \${${NUXT_TOKEN_KEY}}\` },`,
    '  })',
    '})',
    '',
    '// In a page or component',
    `const { data } = await useFetch(${string(route)})`,
  ].join('\n')
}

/**
 * Object entries for the parameters, quoting names that are not
 * identifiers. A `query` object (Nuxt's `useFetch` and `$fetch`) takes
 * numbers and booleans as they are (`literals`); `URLSearchParams` takes
 * only text in TypeScript, so its values stay quoted.
 */
function entries(
  parameters: readonly QueryParameter[],
  indent: string,
  literals = false,
): string[] {
  return parameters.map(([name, value]) => {
    const key = /^[A-Za-z_$][\w$]*$/.test(name) ? name : string(name)

    return `${indent}${key}: ${literals ? literal(value) : string(value)},`
  })
}

/**
 * A boolean, or a number written exactly as JavaScript writes it, as
 * itself; any other value as a string, so `1.50`, `-0`, and integers too
 * large to keep every digit stay as they were sent.
 */
function literal(value: string): string {
  const number = Number(value)
  const exact = value !== '' && Number.isFinite(number) && String(number) === value

  return exact || value === 'true' || value === 'false' ? value : string(value)
}

/** A single-quoted JavaScript string. */
function string(value: string): string {
  return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
}

/** A single-quoted shell word. */
function shell(value: string): string {
  return `'${value.replace(/'/g, `'\\''`)}'`
}
