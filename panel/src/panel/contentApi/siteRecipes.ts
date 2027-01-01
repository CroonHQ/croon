import type { Locale, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { TOKEN_VARIABLE } from './examples'

/**
 * What the guide to connect a site hands out, built from this installation
 * and its models: the environment file, each recipe's files, and a prompt
 * for an agent. Pure, so the panel only renders what it returns. Secrets
 * never enter a recipe or the prompt: both read them from the environment.
 */

export const SITE_FRAMEWORKS = ['next', 'astro', 'nuxt', 'sveltekit', 'other'] as const
export type SiteFramework = (typeof SITE_FRAMEWORKS)[number]

export const NUXT_RECIPES = ['static', 'sync', 'isr'] as const
export type NuxtRecipe = (typeof NUXT_RECIPES)[number]

export const ISR_HOSTS = ['vercel', 'netlify'] as const
export type IsrHost = (typeof ISR_HOSTS)[number]

/** What a site is being connected with. */
export interface SiteChoice {
  framework: SiteFramework
  recipe: NuxtRecipe
  host: IsrHost
}

export interface RecipeFile {
  path: string
  code: string
}

/** How long an ISR page may stay cached, in seconds, when nothing purges it. */
const ISR_SECONDS = 3600

const WEBHOOK_SECRET_VARIABLE = 'CROON_WEBHOOK_SECRET'
const BYPASS_TOKEN_VARIABLE = 'VERCEL_BYPASS_TOKEN'
/** The cookie that keeps an editor's preview credential on the site. */
const PREVIEW_COOKIE = 'croon_preview'
/** Stands for the token until one is created, since a secret is shown only once. */
const TOKEN_PLACEHOLDER = 'crt_your_content_token'

/** The names a recipe's code uses for one model. */
interface RecipeModel {
  apiKey: string
  /** The API name of its slug field; records are addressed by ID without one. */
  slug: string | null
  title: string
  /** Whether editors order its records by hand, which a site's own copy must follow. */
  manual: boolean
}

/** Stands for a model until the project has a collection to build the recipe from. */
const SAMPLE_MODEL: RecipeModel = {
  apiKey: 'articles',
  slug: 'slug',
  title: 'title',
  manual: false,
}

function recipeModel(model: Model | undefined): RecipeModel {
  if (!model || model.kind !== 'collection') return SAMPLE_MODEL

  const title =
    model.fields.find((field) => field.id === model.titleField) ??
    model.fields.find((field) => field.type === 'text')

  return {
    apiKey: model.apiKey,
    slug: model.fields.find((field) => field.type === 'slug')?.apiKey ?? null,
    title: title?.apiKey ?? 'id',
    manual: model.defaultOrder?.by === 'manual',
  }
}

/** Whether the recipe chosen refreshes pages from a signed webhook instead of rebuilding. */
function usesWebhook(choice: SiteChoice): boolean {
  return choice.framework === 'next' || (choice.framework === 'nuxt' && choice.recipe === 'isr')
}

/** The environment file of the site, with `secret` when a token was just created. */
export function environmentFile(baseUrl: string, choice: SiteChoice, secret = ''): string {
  const lines = [`CROON_URL=${baseUrl}`, `${TOKEN_VARIABLE}=${secret || TOKEN_PLACEHOLDER}`]

  if (usesWebhook(choice)) lines.push(`${WEBHOOK_SECRET_VARIABLE}=the_secret_of_the_webhook`)
  if (choice.framework === 'nuxt' && choice.recipe === 'isr' && choice.host === 'vercel') {
    lines.push(`${BYPASS_TOKEN_VARIABLE}=a_random_32_character_secret`)
  }

  return lines.join('\n')
}

/** The files of the recipe chosen, for `model` or a sample without a collection. */
export function recipeFiles(choice: SiteChoice, model: Model | undefined): RecipeFile[] {
  const target = recipeModel(model)

  if (choice.framework === 'astro') return astroFiles(target)
  if (choice.framework === 'next') return nextFiles(target)
  if (choice.framework === 'sveltekit') return svelteKitFiles(target)
  if (choice.framework === 'other') return []

  switch (choice.recipe) {
    case 'static':
      return [
        nuxtConfig(staticConfig(target)),
        croonFetchFile(),
        ...fetchedRoutes(target),
        ...nuxtPages(target, null),
      ]
    case 'sync':
      return [
        nuxtConfig(staticConfig(target)),
        syncFile(),
        ...syncedRoutes(target),
        ...nuxtPages(target, null),
      ]
    case 'isr':
      return [
        nuxtConfig(isrConfig(target, choice.host), isrRuntimeConfig(choice.host)),
        croonFetchFile(),
        ...fetchedRoutes(target),
        ...nuxtPages(target, choice.host),
        choice.host === 'vercel' ? vercelWebhook(target) : netlifyWebhook(target),
      ]
  }
}

/**
 * The files that let editors see drafts on a Nuxt site: the route the
 * "Open preview" button sends them to, the route that ends the preview, and
 * the fetch helper reading the cookie, which replaces the recipe's. Pages
 * must render on demand while the cookie exists, so a prerendered site
 * needs these as server routes.
 */
export function previewFiles(): RecipeFile[] {
  return [
    {
      path: 'server/api/preview.get.ts',
      code: [
        "import { recordPath } from '~~/shared/routes'",
        '',
        '/** Receives the preview: keeps the credential for an hour and opens the page. */',
        'export default defineEventHandler(async (event) => {',
        "  const { model, locale, slug = '', token } = getQuery<Record<string, string>>(event)",
        '',
        "  if (!model || !locale || !token?.startsWith('crp_')) throw createError({ statusCode: 400 })",
        '',
        '  const { croonUrl } = useRuntimeConfig(event)',
        '',
        '  // A 200 answer means Croon knows the credential; anything else throws.',
        '  await $fetch(`${croonUrl}/api/content`, {',
        '    headers: { Authorization: `Bearer ${token}` },',
        '  }).catch(() => {',
        '    throw createError({ statusCode: 401 })',
        '  })',
        '',
        `  setCookie(event, '${PREVIEW_COOKIE}', token, {`,
        '    httpOnly: true,',
        '    secure: true,',
        "    sameSite: 'lax',",
        '    maxAge: 3600,',
        "    path: '/',",
        '  })',
        '',
        '  const path = recordPath(model, slug, locale)',
        '',
        '  // Only pages of this site (never `//host` or `/\\host`): a model or language without a route has none.',
        '  if (!/^\\/(?![/\\\\])/.test(path)) {',
        "    throw createError({ statusCode: 404, statusMessage: 'This content has no page on the site.' })",
        '  }',
        '',
        '  return sendRedirect(event, path)',
        '})',
      ].join('\n'),
    },
    {
      path: 'server/api/preview-exit.get.ts',
      code: [
        '/** Ends the preview: the site shows published content again. */',
        'export default defineEventHandler((event) => {',
        `  deleteCookie(event, '${PREVIEW_COOKIE}', { path: '/' })`,
        '',
        "  return sendRedirect(event, '/')",
        '})',
      ].join('\n'),
    },
    croonFetchFile(true),
  ]
}

function addressOf(target: RecipeModel): string {
  return target.slug ?? 'id'
}

function nuxtConfig(lines: readonly string[], runtime: readonly string[] = []): RecipeFile {
  return {
    path: 'nuxt.config.ts',
    code: [
      'export default defineNuxtConfig({',
      '  // Keys outside `public` stay on the server: the token never reaches browsers.',
      '  runtimeConfig: {',
      '    croonUrl: process.env.CROON_URL,',
      `    croonContentToken: process.env.${TOKEN_VARIABLE},`,
      ...runtime,
      '  },',
      '  modules: [',
      '    // Stops `nuxt dev` and the build early, naming what is missing.',
      '    // Not `nuxt prepare`, which runs on install, before `.env` exists.',
      '    (_, nuxt) => {',
      '      if (nuxt.options._prepare) return',
      '',
      "      nuxt.hook('build:before', () => {",
      `        const missing = ['CROON_URL', '${TOKEN_VARIABLE}'].filter((name) => !process.env[name])`,
      '',
      "        if (missing.length) throw new Error(`Set ${missing.join(' and ')}: see .env`)",
      '      })',
      '    },',
      '  ],',
      ...lines,
      '})',
    ].join('\n'),
  }
}

function staticConfig(target: RecipeModel): string[] {
  return [
    '  nitro: {',
    `    prerender: { crawlLinks: true, routes: ['/${target.apiKey}'] },`,
    '  },',
  ]
}

function isrRuntimeConfig(host: IsrHost): string[] {
  return [
    `    croonWebhookSecret: process.env.${WEBHOOK_SECRET_VARIABLE},`,
    ...(host === 'vercel' ? [`    vercelBypassToken: process.env.${BYPASS_TOKEN_VARIABLE},`] : []),
  ]
}

function isrConfig(target: RecipeModel, host: IsrHost): string[] {
  // Vercel caches each query string apart, and the webhook revalidates addresses without one.
  const rule =
    host === 'vercel' ? `{ expiration: ${ISR_SECONDS}, allowQuery: [] }` : String(ISR_SECONDS)

  return [
    '  routeRules: {',
    `    '/${target.apiKey}': { isr: ${rule} },`,
    `    '/${target.apiKey}/**': { isr: ${rule} },`,
    '  },',
    ...(host === 'vercel'
      ? [
          '  nitro: {',
          `    vercel: { config: { bypassToken: process.env.${BYPASS_TOKEN_VARIABLE} } },`,
          '  },',
        ]
      : []),
  ]
}

function croonFetchFile(preview = false): RecipeFile {
  return {
    path: 'server/utils/croon.ts',
    code: [
      "import type { H3Event } from 'h3'",
      '',
      preview
        ? "/** Reads the Content API from the server, with an editor's preview credential while they have one. */"
        : '/** Reads the Content API from the server, so the token never reaches browsers. */',
      'export function croonFetch<T>(',
      '  event: H3Event,',
      '  path: string,',
      '  query: Record<string, string | number> = {},',
      '): Promise<T> {',
      '  const { croonUrl, croonContentToken } = useRuntimeConfig(event)',
      ...(preview ? [`  const preview = getCookie(event, '${PREVIEW_COOKIE}')`] : []),
      '',
      '  return $fetch<T>(`${croonUrl}/api/content/${path}`, {',
      preview ? "    query: preview ? { ...query, preview: 'true' } : query," : '    query,',
      preview
        ? '    headers: { Authorization: `Bearer ${preview ?? croonContentToken}` },'
        : '    headers: { Authorization: `Bearer ${croonContentToken}` },',
      '  })',
      '}',
    ].join('\n'),
  }
}

function fetchedRoutes(target: RecipeModel): RecipeFile[] {
  const { apiKey, slug } = target
  const address = addressOf(target)

  return [
    {
      path: `server/api/${apiKey}/index.get.ts`,
      code: [
        'interface Page {',
        '  data: Record<string, unknown>[]',
        '  meta: { total: number }',
        '}',
        '',
        '/** Every published record, a page of 100 at a time. */',
        'export default defineEventHandler(async (event) => {',
        "  const records: Page['data'] = []",
        '  let total = 1',
        '',
        '  for (let offset = 0; offset < total; offset += 100) {',
        `    const page = await croonFetch<Page>(event, '${apiKey}', { limit: 100, offset })`,
        '',
        '    records.push(...page.data)',
        '    total = page.meta.total',
        '  }',
        '',
        '  return records',
        '})',
      ].join('\n'),
    },
    {
      path: `server/api/${apiKey}/[${address}].get.ts`,
      code: slug
        ? [
            'interface Page {',
            '  data: Record<string, unknown>[]',
            '}',
            '',
            'export default defineEventHandler(async (event) => {',
            `  const value = getRouterParam(event, '${slug}') ?? ''`,
            `  const { data } = await croonFetch<Page>(event, '${apiKey}', {`,
            `    'filter[${slug}]': value,`,
            '    limit: 1,',
            '  })',
            '',
            '  if (!data[0]) throw createError({ statusCode: 404 })',
            '',
            '  return data[0]',
            '})',
          ].join('\n')
        : [
            'interface Answer {',
            '  data: Record<string, unknown>',
            '}',
            '',
            'export default defineEventHandler(async (event) => {',
            "  const id = getRouterParam(event, 'id') ?? ''",
            `  const { data } = await croonFetch<Answer>(event, \`${apiKey}/\${id}\`)`,
            '',
            '  return data',
            '})',
          ].join('\n'),
    },
  ]
}

function syncFile(): RecipeFile {
  return {
    path: 'server/utils/croon-sync.ts',
    code: [
      "import { mkdir, readFile, writeFile } from 'node:fs/promises'",
      "import { dirname } from 'node:path'",
      "import type { H3Event } from 'h3'",
      '',
      'export type CroonRecord = Record<string, unknown> & { id: string; model: string }',
      '',
      'interface Entry {',
      "  type: string // 'upsert', 'delete', or one added since, to skip",
      '  id: string',
      '  record?: CroonRecord',
      '}',
      '',
      'interface Answer {',
      '  data: Entry[]',
      '  meta: { cursor: string; hasMore: boolean; schemaChanged: boolean }',
      '}',
      '',
      '// Hosts keep this folder between builds.',
      "const store = 'node_modules/.cache/croon/content.json'",
      'let content: Promise<Record<string, CroonRecord>> | undefined',
      '',
      'async function sync(event: H3Event): Promise<Record<string, CroonRecord>> {',
      '  const { croonUrl, croonContentToken } = useRuntimeConfig(event)',
      "  const saved = await readFile(store, 'utf8').then(JSON.parse).catch(() => null)",
      '  let records: Record<string, CroonRecord> = saved?.records ?? {}',
      '  let cursor: string | null = saved?.cursor ?? null',
      '',
      '  for (;;) {',
      "    const query = cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''",
      '    const response = await fetch(`${croonUrl}/api/sync${query}`, {',
      '      headers: { Authorization: `Bearer ${croonContentToken}` },',
      '    })',
      '',
      '    // Too old for the change log: list every record again.',
      '    if (response.status === 410) {',
      '      records = {}',
      '      cursor = null',
      '      continue',
      '    }',
      '',
      '    if (!response.ok) throw new Error(`Croon answered ${response.status}`)',
      '',
      '    const { data, meta } = (await response.json()) as Answer',
      '',
      '    // A new structure may need records this copy does not hold.',
      '    if (meta.schemaChanged && cursor) {',
      '      records = {}',
      '      cursor = null',
      '      continue',
      '    }',
      '',
      '    for (const entry of data) {',
      "      if (entry.type === 'delete') delete records[entry.id]",
      "      else if (entry.type === 'upsert' && entry.record) records[entry.id] = entry.record",
      '    }',
      '',
      '    cursor = meta.cursor',
      '',
      '    if (!meta.hasMore) break',
      '  }',
      '',
      '  await mkdir(dirname(store), { recursive: true })',
      '  await writeFile(store, JSON.stringify({ cursor, records }))',
      '',
      '  return records',
      '}',
      '',
      '/** The records of this build, synced once however many pages ask for them. */',
      'export function croonRecords(event: H3Event): Promise<Record<string, CroonRecord>> {',
      '  content ??= sync(event)',
      '',
      '  return content',
      '}',
    ].join('\n'),
  }
}

function syncedRoutes(target: RecipeModel): RecipeFile[] {
  const { apiKey } = target
  const address = addressOf(target)
  const list = `Object.values(records).filter((record) => record.model === '${apiKey}')`

  return [
    {
      path: `server/api/${apiKey}/index.get.ts`,
      code: [
        'export default defineEventHandler(async (event) => {',
        '  const records = await croonRecords(event)',
        // The copy keeps records as they arrived, not in the order editors gave them.
        ...(target.manual
          ? [
              '  const position = (meta: unknown): number =>',
              '    (meta as { position?: number } | null)?.position ?? 0',
              '',
              '  // In the order editors dragged them into, which a move changes.',
              `  return ${list}`,
              '    .sort((a, b) => position(a.meta) - position(b.meta))',
            ]
          : ['', `  return ${list}`]),
        '})',
      ].join('\n'),
    },
    {
      path: `server/api/${apiKey}/[${address}].get.ts`,
      code: [
        'export default defineEventHandler(async (event) => {',
        `  const value = getRouterParam(event, '${address}')`,
        '  const records = await croonRecords(event)',
        '  const record = Object.values(records).find(',
        `    (item) => item.model === '${apiKey}' && item.${address} === value,`,
        '  )',
        '',
        '  if (!record) throw createError({ statusCode: 404 })',
        '',
        '  return record',
        '})',
      ].join('\n'),
    },
  ]
}

const LIST_ERROR = 'if (error.value) throw createError({ statusCode: 500, fatal: true })'

const RECORD_ERROR = [
  '// A record Croon does not publish answers 404; anything else, such as Croon not',
  '// answering, fails the build or the render.',
  'if (error.value) {',
  '  throw createError({ statusCode: error.value.statusCode === 404 ? 404 : 500, fatal: true })',
  '}',
]

/** The list and detail pages; on Netlify, each tags its response so a webhook can purge it. */
function nuxtPages(target: RecipeModel, host: IsrHost | null): RecipeFile[] {
  const { apiKey, title } = target
  const address = addressOf(target)
  const tagged = host === 'netlify'

  return [
    { path: 'app/app.vue', code: '<template>\n  <NuxtPage />\n</template>' },
    {
      path: `app/pages/${apiKey}/index.vue`,
      code: [
        '<script setup lang="ts">',
        `const { data: records, error } = await useFetch<Record<string, unknown>[]>('/api/${apiKey}')`,
        '',
        '// Fails the build or the render, so an outage never publishes an empty list.',
        LIST_ERROR,
        ...(tagged ? ['', `useResponseHeader('Netlify-Cache-Tag').value = 'croon-${apiKey}'`] : []),
        '</script>',
        '',
        '<template>',
        '  <ul>',
        `    <li v-for="record in records" :key="String(record.id)">`,
        `      <NuxtLink :to="\`/${apiKey}/\${record.${address}}\`">{{ record.${title} }}</NuxtLink>`,
        '    </li>',
        '  </ul>',
        '</template>',
      ].join('\n'),
    },
    {
      path: `app/pages/${apiKey}/[${address}].vue`,
      code: [
        '<script setup lang="ts">',
        'const route = useRoute()',
        `const { data: record, error } = await useFetch<Record<string, unknown>>(`,
        `  \`/api/${apiKey}/\${route.params.${address}}\`,`,
        ')',
        '',
        ...RECORD_ERROR,
        ...(tagged
          ? ['', "useResponseHeader('Netlify-Cache-Tag').value = `croon-${record.value?.id}`"]
          : []),
        '</script>',
        '',
        '<template>',
        `  <h1>{{ record?.${title} }}</h1>`,
        '</template>',
      ].join('\n'),
    },
  ]
}

/** The lines every webhook route starts with: refuses requests Croon did not sign. */
function verifiedDelivery(): string[] {
  return [
    "  const body = (await readRawBody(event)) ?? ''",
    "  const timestamp = getHeader(event, 'x-croon-timestamp') ?? ''",
    "  const signature = getHeader(event, 'x-croon-signature') ?? ''",
    "  const expected = `sha256=${createHmac('sha256', croonWebhookSecret).update(`${timestamp}.${body}`).digest('hex')}`",
    '  const fresh = Math.abs(Date.now() / 1000 - Number(timestamp)) < 300',
    '  const expectedBytes = Buffer.from(expected)',
    '  const signatureBytes = Buffer.from(signature)',
    '  const valid =',
    '    fresh &&',
    '    expectedBytes.length === signatureBytes.length &&',
    '    timingSafeEqual(expectedBytes, signatureBytes)',
    '',
    '  if (!valid) throw createError({ statusCode: 401 })',
    '',
    '  const { events } = JSON.parse(body) as Delivery',
  ]
}

const DELIVERY_TYPE = [
  'interface Delivery {',
  '  events: { event: string; record?: { id: string; model: string } }[]',
  '}',
]

/**
 * Vercel revalidates by address, so only records that can still be read
 * are purged: a page of a record taken down expires on its own.
 */
function vercelWebhook(target: RecipeModel): RecipeFile {
  const { apiKey } = target
  const address = addressOf(target)

  return {
    path: 'server/api/croon-webhook.post.ts',
    code: [
      "import { createHmac, timingSafeEqual } from 'node:crypto'",
      '',
      ...DELIVERY_TYPE,
      '',
      'export default defineEventHandler(async (event) => {',
      '  const { croonWebhookSecret, vercelBypassToken } = useRuntimeConfig(event)',
      ...verifiedDelivery(),
      `  const paths = new Set(['/${apiKey}'])`,
      '',
      '  for (const { event: name, record } of events) {',
      `    if (record?.model !== '${apiKey}' || !['record.published', 'record.rewritten'].includes(name)) continue`,
      '',
      `    const answer = await croonFetch<{ data: Record<string, unknown> }>(event, \`${apiKey}/\${record.id}\`).catch(() => null)`,
      '',
      `    if (answer) paths.add(\`/${apiKey}/\${answer.data.${address}}\`)`,
      '  }',
      '',
      '  const { origin } = getRequestURL(event)',
      '',
      '  await Promise.all(',
      '    [...paths].flatMap((path) => [path, `${path}/_payload.json`]).map((path) =>',
      '      $fetch(`${origin}${path}`, {',
      "        method: 'HEAD',",
      "        headers: { 'x-prerender-revalidate': vercelBypassToken },",
      '      }),',
      '    ),',
      '  )',
      '',
      '  return { revalidated: paths.size }',
      '})',
    ].join('\n'),
  }
}

/** Netlify purges by the tags pages set, which also reach records taken down. */
function netlifyWebhook(target: RecipeModel): RecipeFile {
  const { apiKey } = target

  return {
    path: 'server/api/croon-webhook.post.ts',
    code: [
      "import { createHmac, timingSafeEqual } from 'node:crypto'",
      "import { purgeCache } from '@netlify/cache'",
      '',
      ...DELIVERY_TYPE,
      '',
      'export default defineEventHandler(async (event) => {',
      '  const { croonWebhookSecret } = useRuntimeConfig(event)',
      ...verifiedDelivery(),
      `  const records = events.flatMap(({ record }) => (record?.model === '${apiKey}' ? [record.id] : []))`,
      '',
      `  await purgeCache({ tags: ['croon-${apiKey}', ...records.map((id) => \`croon-\${id}\`)] })`,
      '',
      '  return { purged: records.length }',
      '})',
    ].join('\n'),
  }
}

/**
 * Next.js (App Router): pages built ahead and cached, whose reads share one
 * tag per model. The webhook expires the tag, so a change, a deletion, or a
 * new slug all refresh, each page on its next visit.
 */
function nextFiles(target: RecipeModel): RecipeFile[] {
  const { apiKey, slug, title } = target
  const address = addressOf(target)

  return [
    {
      path: 'next.config.ts',
      code: [
        "import type { NextConfig } from 'next'",
        '',
        'const nextConfig: NextConfig = {',
        '  // Off, so the page of a deleted record answers a real 404 and never its old content.',
        '  cacheComponents: false,',
        '}',
        '',
        'export default nextConfig',
      ].join('\n'),
    },
    {
      path: 'src/lib/croon.ts',
      code: [
        'export type CroonRecord = Record<string, unknown> & { id: string }',
        '',
        'interface Page {',
        '  data: CroonRecord[]',
        '  meta: { total: number }',
        '}',
        '',
        `/** Reads the Content API on the server. The webhook refreshes what carries this tag. */`,
        'async function croonFetch<T>(model: string, path: string): Promise<T | null> {',
        '  const response = await fetch(`${process.env.CROON_URL}/api/content/${path}`, {',
        `    headers: { Authorization: \`Bearer \${process.env.${TOKEN_VARIABLE}}\` },`,
        `    next: { tags: [\`croon-\${model}\`], revalidate: ${ISR_SECONDS} },`,
        '  })',
        '',
        '  if (response.status === 404) return null',
        '  if (!response.ok) throw new Error(`Croon answered ${response.status}`)',
        '',
        '  return (await response.json()) as T',
        '}',
        '',
        '/** Every published record of a model, a page of 100 at a time. */',
        'export async function croonRecords(model: string): Promise<CroonRecord[]> {',
        '  const records: CroonRecord[] = []',
        '  let total = 1',
        '',
        '  for (let offset = 0; offset < total; offset += 100) {',
        '    const page = await croonFetch<Page>(model, `${model}?limit=100&offset=${offset}`)',
        '',
        '    if (!page) throw new Error(`Croon has no model ${model}`)',
        '',
        '    records.push(...page.data)',
        '    total = page.meta.total',
        '  }',
        '',
        '  return records',
        '}',
        '',
        'export async function croonRecord(model: string, value: string): Promise<CroonRecord | null> {',
        ...(slug
          ? [
              `  const query = \`filter[${slug}]=\${encodeURIComponent(value)}&limit=1\``,
              '  const page = await croonFetch<Page>(model, `${model}?${query}`)',
              '',
              '  return page?.data[0] ?? null',
            ]
          : [
              '  const answer = await croonFetch<{ data: CroonRecord }>(',
              '    model,',
              '    `${model}/${encodeURIComponent(value)}`,',
              '  )',
              '',
              '  return answer?.data ?? null',
            ]),
        '}',
      ].join('\n'),
    },
    {
      path: `src/app/${apiKey}/page.tsx`,
      code: [
        "import Link from 'next/link'",
        "import { croonRecords } from '../../lib/croon'",
        '',
        'export default async function Page() {',
        `  const records = await croonRecords('${apiKey}')`,
        '',
        '  return (',
        '    <ul>',
        `      {records.filter((record) => record.${address}).map((record) => (`,
        '        <li key={record.id}>',
        `          <Link href={\`/${apiKey}/\${record.${address}}\`}>{String(record.${title} ?? '')}</Link>`,
        '        </li>',
        '      ))}',
        '    </ul>',
        '  )',
        '}',
      ].join('\n'),
    },
    {
      path: `src/app/${apiKey}/[${address}]/page.tsx`,
      code: [
        "import { notFound } from 'next/navigation'",
        "import { croonRecord, croonRecords } from '../../../lib/croon'",
        '',
        'export async function generateStaticParams() {',
        `  const records = await croonRecords('${apiKey}')`,
        '',
        '  return records',
        `    .filter((record) => record.${address})`,
        `    .map((record) => ({ ${address}: String(record.${address}) }))`,
        '}',
        '',
        `export default async function Page({ params }: { params: Promise<{ ${address}: string }> }) {`,
        `  const { ${address} } = await params`,
        `  const record = await croonRecord('${apiKey}', ${address})`,
        '',
        '  if (!record) notFound()',
        '',
        `  return <h1>{String(record.${title} ?? '')}</h1>`,
        '}',
      ].join('\n'),
    },
    {
      path: 'src/app/api/croon-webhook/route.ts',
      code: [
        "import { createHmac, timingSafeEqual } from 'node:crypto'",
        "import { revalidateTag } from 'next/cache'",
        '',
        ...DELIVERY_TYPE,
        '',
        'export async function POST(request: Request) {',
        `  const secret = process.env.${WEBHOOK_SECRET_VARIABLE}`,
        '',
        `  if (!secret) throw new Error('${WEBHOOK_SECRET_VARIABLE} is not set')`,
        '',
        '  const body = await request.text()',
        "  const timestamp = request.headers.get('x-croon-timestamp') ?? ''",
        "  const signature = request.headers.get('x-croon-signature') ?? ''",
        "  const expected = `sha256=${createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex')}`",
        '  const fresh = Math.abs(Date.now() / 1000 - Number(timestamp)) < 300',
        '  const expectedBytes = Buffer.from(expected)',
        '  const signatureBytes = Buffer.from(signature)',
        '  const valid =',
        '    fresh &&',
        '    expectedBytes.length === signatureBytes.length &&',
        '    timingSafeEqual(expectedBytes, signatureBytes)',
        '',
        "  if (!valid) return Response.json({ error: 'Invalid signature' }, { status: 401 })",
        '',
        '  if (!body) {',
        "    return Response.json({ error: 'Set the webhook to send a JSON body' }, { status: 400 })",
        '  }',
        '',
        '  const { events } = JSON.parse(body) as Delivery',
        '  // A long burst lists only its first events, so it refreshes the model too.',
        '  const changed = events.some(',
        `    ({ event, record }) => record?.model === '${apiKey}' || event === 'events.omitted',`,
        '  )',
        '',
        `  if (changed) revalidateTag('croon-${apiKey}', { expire: 0 })`,
        '',
        '  return Response.json({ revalidated: changed })',
        '}',
      ].join('\n'),
    },
  ]
}

/** SvelteKit: pages prerendered while the site builds, reading through a server-only module. */
function svelteKitFiles(target: RecipeModel): RecipeFile[] {
  const { apiKey, slug, title } = target
  const address = addressOf(target)

  return [
    {
      path: 'vite.config.ts',
      code: [
        "import adapter from '@sveltejs/adapter-static'",
        "import { sveltekit } from '@sveltejs/kit/vite'",
        "import { defineConfig } from 'vite'",
        '',
        'export default defineConfig({',
        '  plugins: [',
        '    sveltekit({',
        '      adapter: adapter(),',
        '      // A model without records has no detail pages to find.',
        "      prerender: { handleUnseenRoutes: 'ignore' },",
        '    }),',
        '  ],',
        '})',
      ].join('\n'),
    },
    {
      path: 'src/routes/+layout.ts',
      code: '// Every page is generated while the site builds.\nexport const prerender = true',
    },
    {
      path: 'src/env.ts',
      code: [
        "import { defineEnvVars } from '@sveltejs/kit/env'",
        '',
        '// Variables are private unless they say otherwise.',
        `export const variables = defineEnvVars({ CROON_URL: {}, ${TOKEN_VARIABLE}: {} })`,
      ].join('\n'),
    },
    {
      path: 'src/lib/server/croon.ts',
      code: [
        `import { CROON_URL, ${TOKEN_VARIABLE} } from '$app/env/private'`,
        '',
        'export type CroonRecord = Record<string, unknown> & { id: string }',
        '',
        'interface Page {',
        '  data: CroonRecord[]',
        '  meta: { total: number }',
        '}',
        '',
        'async function croonFetch<T>(path: string): Promise<T | null> {',
        '  const response = await fetch(`${CROON_URL}/api/content/${path}`, {',
        `    headers: { Authorization: \`Bearer \${${TOKEN_VARIABLE}}\` },`,
        '  })',
        '',
        '  if (response.status === 404) return null',
        '  if (!response.ok) throw new Error(`Croon answered ${response.status}`)',
        '',
        '  return (await response.json()) as T',
        '}',
        '',
        '/** Every published record of a model, a page of 100 at a time. */',
        'export async function croonRecords(model: string): Promise<CroonRecord[]> {',
        '  const records: CroonRecord[] = []',
        '  let total = 1',
        '',
        '  for (let offset = 0; offset < total; offset += 100) {',
        '    const page = await croonFetch<Page>(`${model}?limit=100&offset=${offset}`)',
        '',
        '    if (!page) throw new Error(`Croon has no model ${model}`)',
        '',
        '    records.push(...page.data)',
        '    total = page.meta.total',
        '  }',
        '',
        '  return records',
        '}',
        '',
        'export async function croonRecord(model: string, value: string): Promise<CroonRecord | null> {',
        ...(slug
          ? [
              `  const query = \`filter[${slug}]=\${encodeURIComponent(value)}&limit=1\``,
              '  const page = await croonFetch<Page>(`${model}?${query}`)',
              '',
              '  return page?.data[0] ?? null',
            ]
          : [
              '  const answer = await croonFetch<{ data: CroonRecord }>(`${model}/${encodeURIComponent(value)}`)',
              '',
              '  return answer?.data ?? null',
            ]),
        '}',
      ].join('\n'),
    },
    {
      path: `src/routes/${apiKey}/+page.server.ts`,
      code: [
        "import { croonRecords } from '../../lib/server/croon'",
        '',
        'export async function load() {',
        `  const records = await croonRecords('${apiKey}')`,
        '',
        `  return { records: records.filter((record) => record.${address}) }`,
        '}',
      ].join('\n'),
    },
    {
      path: `src/routes/${apiKey}/+page.svelte`,
      code: [
        '<script lang="ts">',
        '  let { data } = $props()',
        '</script>',
        '',
        '<ul>',
        '  {#each data.records as record (record.id)}',
        `    <li><a href={\`/${apiKey}/\${record.${address}}\`}>{record.${title}}</a></li>`,
        '  {/each}',
        '</ul>',
      ].join('\n'),
    },
    {
      path: `src/routes/${apiKey}/[${address}]/+page.server.ts`,
      code: [
        "import { error } from '@sveltejs/kit'",
        "import { croonRecord, croonRecords } from '../../../lib/server/croon'",
        '',
        'export async function entries() {',
        `  const records = await croonRecords('${apiKey}')`,
        '',
        '  return records',
        `    .filter((record) => record.${address})`,
        `    .map((record) => ({ ${address}: String(record.${address}) }))`,
        '}',
        '',
        'export async function load({ params }) {',
        `  const record = await croonRecord('${apiKey}', params.${address})`,
        '',
        '  if (!record) error(404)',
        '',
        '  return { record }',
        '}',
      ].join('\n'),
    },
    {
      path: `src/routes/${apiKey}/[${address}]/+page.svelte`,
      code: [
        '<script lang="ts">',
        '  let { data } = $props()',
        '</script>',
        '',
        `<h1>{data.record.${title}}</h1>`,
      ].join('\n'),
    },
  ]
}

/**
 * Astro: a static site whose build reads every published record. The two
 * variables are server secrets declared in `astro.config.mjs`, so the token
 * never ships to browsers and a missing one stops the build before it starts.
 */
function astroFiles(target: RecipeModel): RecipeFile[] {
  const { apiKey, slug, title } = target
  const address = addressOf(target)

  return [
    {
      path: 'astro.config.mjs',
      code: [
        '// @ts-check',
        "import { defineConfig, envField } from 'astro/config'",
        '',
        '// The site is static: `astro build` reads Croon and writes every page.',
        'export default defineConfig({',
        '  env: {',
        "    // Read from `.env` or the host's settings, on the server only, and checked",
        '    // before the build starts.',
        '    schema: {',
        "      CROON_URL: envField.string({ context: 'server', access: 'secret', url: true }),",
        `      ${TOKEN_VARIABLE}: envField.string({ context: 'server', access: 'secret' }),`,
        '    },',
        '    validateSecrets: true,',
        '  },',
        '})',
      ].join('\n'),
    },
    {
      path: 'src/lib/croon.ts',
      code: [
        `import { ${TOKEN_VARIABLE}, CROON_URL } from 'astro:env/server'`,
        '',
        'export type CroonRecord = Record<string, unknown> & { id: string }',
        '',
        'interface Page {',
        '  data: CroonRecord[]',
        '  meta: { total: number }',
        '}',
        '',
        '/** Reads the Content API while the site builds. The token is a server secret. */',
        'async function croonFetch<T>(path: string): Promise<T | null> {',
        '  const response = await fetch(`${CROON_URL}/api/content/${path}`, {',
        `    headers: { Authorization: \`Bearer \${${TOKEN_VARIABLE}}\` },`,
        '  })',
        '',
        '  if (response.status === 404) return null',
        '  if (!response.ok) throw new Error(`Croon answered ${response.status}`)',
        '',
        '  return (await response.json()) as T',
        '}',
        '',
        '/** Every published record of a model, a page of 100 at a time. */',
        'export async function croonRecords(model: string): Promise<CroonRecord[]> {',
        '  const records: CroonRecord[] = []',
        '  let total = 1',
        '',
        '  for (let offset = 0; offset < total; offset += 100) {',
        '    const page = await croonFetch<Page>(`${model}?limit=100&offset=${offset}`)',
        '',
        '    if (!page) throw new Error(`Croon has no model ${model}`)',
        '',
        '    records.push(...page.data)',
        '    total = page.meta.total',
        '  }',
        '',
        '  return records',
        '}',
        '',
        'export async function croonRecord(model: string, value: string): Promise<CroonRecord | null> {',
        ...(slug
          ? [
              `  const query = \`filter[${slug}]=\${encodeURIComponent(value)}&limit=1\``,
              '  const page = await croonFetch<Page>(`${model}?${query}`)',
              '',
              '  return page?.data[0] ?? null',
            ]
          : [
              '  const answer = await croonFetch<{ data: CroonRecord }>(`${model}/${encodeURIComponent(value)}`)',
              '',
              '  return answer?.data ?? null',
            ]),
        '}',
      ].join('\n'),
    },
    {
      path: `src/pages/${apiKey}/index.astro`,
      code: [
        '---',
        "import { croonRecords } from '../../lib/croon'",
        '',
        `const records = await croonRecords('${apiKey}')`,
        '---',
        '<ul>',
        `  {records.filter((record) => record.${address}).map((record) => (`,
        `    <li><a href={\`/${apiKey}/\${record.${address}}\`}>{record.${title}}</a></li>`,
        '  ))}',
        '</ul>',
      ].join('\n'),
    },
    {
      path: `src/pages/${apiKey}/[${address}].astro`,
      code: [
        '---',
        "import { croonRecord, croonRecords } from '../../lib/croon'",
        '',
        'export async function getStaticPaths() {',
        `  const records = await croonRecords('${apiKey}')`,
        '',
        '  return records',
        `    .filter((record) => record.${address})`,
        `    .map((record) => ({ params: { ${address}: String(record.${address}) } }))`,
        '}',
        '',
        '// Read here rather than passed from getStaticPaths, which `astro dev` keeps',
        '// between requests: in development each reload shows the record as it is.',
        `const record = await croonRecord('${apiKey}', Astro.params.${address})`,
        '',
        "if (!record) return Astro.rewrite('/404')",
        '---',
        `<h1>{record.${title}}</h1>`,
      ].join('\n'),
    },
  ]
}

/** What the agent is told to set up, in the words of the recipe chosen. */
function recipeSummary(choice: SiteChoice): string {
  if (choice.framework === 'astro') {
    return 'A static Astro 5+ site: every build reads all published content from the Content API.'
  }
  if (choice.framework === 'sveltekit') {
    return 'A prerendered SvelteKit 3 site: every build reads all published content from the Content API.'
  }
  if (choice.framework === 'other') {
    return "This site reads its content from the Content API, in the way that suits the site's framework. Read from server code whenever the framework has it."
  }
  if (choice.framework === 'next') {
    return 'A Next.js 16 site (App Router): pages are built ahead and stay cached, and a signed Croon webhook refreshes them when content changes, without a new build.'
  }

  switch (choice.recipe) {
    case 'static':
      return 'A static Nuxt site (`nuxt generate`): every build reads all published content.'
    case 'sync':
      return 'A static Nuxt site (`nuxt generate`) that keeps a copy of the content in the build cache and asks `/api/sync` only for what changed since the last build.'
    case 'isr':
      return `A server-rendered Nuxt site on ${choice.host === 'vercel' ? 'Vercel' : 'Netlify'} with ISR: pages render on first visit and stay cached, and a signed Croon webhook purges the pages that changed.`
  }
}

/**
 * A prompt to hand an agent the same setup: this installation's address,
 * the models with their API names, and the recipe's files. It names the
 * environment variables and never holds a token.
 */
export function agentPrompt(
  baseUrl: string,
  choice: SiteChoice,
  models: readonly Model[],
  locales: readonly Locale[],
  model: Model | undefined,
): string {
  const publicLocales = locales.filter((locale) => locale.status === 'public')
  const names = {
    nuxt: 'Nuxt ',
    next: 'Next.js ',
    sveltekit: 'SvelteKit ',
    astro: 'Astro ',
    other: '',
  }
  const netlify =
    choice.framework === 'nuxt' && choice.recipe === 'isr' && choice.host === 'netlify'
  const variables = environmentFile(baseUrl, choice)
    .split('\n')
    .map((line) => `\`${line.split('=')[0]}\``)
    .join(', ')
  // A field whose type is missing is not served, so sites are not told of it.
  const { isLocked } = useSchema()
  const modelLines = models.map((item) => {
    const fields = item.fields
      .filter((field) => !isLocked(field))
      .map((field) => `${field.apiKey} (${field.type})`)
      .join(', ')

    return `- \`${item.apiKey}\` (${item.kind}${item.publicRead ? ', public' : ''}): ${fields || 'no fields yet'}`
  })
  const files = recipeFiles(choice, model).flatMap((file) => [
    `### ${file.path}`,
    '',
    '```' + (file.path.split('.').pop() ?? ''),
    file.code,
    '```',
    '',
  ])

  return [
    `Connect this ${names[choice.framework]}site to its Croon CMS.`,
    '',
    `Goal: ${recipeSummary(choice)}`,
    '',
    '## Croon',
    '',
    `- Address: ${baseUrl}`,
    `- Content API: \`GET ${baseUrl}/api/content/{model}\`, and \`/{id}\` for one record. Lists answer \`{ data, meta: { total, limit, offset } }\`.`,
    `- Access: send \`Authorization: Bearer \` with the token in \`${TOKEN_VARIABLE}\`. Public models need no token.`,
    `- Languages: ${publicLocales.map((locale) => locale.code).join(', ') || 'none public yet'}. Ask for one with \`locale=\`; the first is the default.`,
    '- Query parameters: `filter[field]`, `sort`, `limit` (up to 100), `offset`, `fields`, `include`, and `placeholders=true` for a tiny version of each image (`placeholder`, a data URI or null) to show while it loads.',
    '',
    '## Models',
    '',
    ...(modelLines.length > 0 ? modelLines : ['- None yet: create them in Croon first.']),
    '',
    '## Rules',
    '',
    `- Read the secrets from the environment (\`.env\` locally, the host's settings in production): ${variables}. Ask me for their values, and never commit them.`,
    '- The content token stays on the server: never send it to browsers or put it in public runtime config.',
    `- Croon writes the TypeScript types of these models (\`croon.types.ts\`): read them with its \`schema.types\` tool if you are connected to it through MCP, or ask me for the file, and type the content with them.`,
    ...(files.length > 0
      ? ["- Adapt the pages below to the site's own design and to the models above."]
      : []),
    ...(choice.framework === 'sveltekit' ? ['- Install `@sveltejs/adapter-static`.'] : []),
    ...(usesWebhook(choice)
      ? [
          `- In Croon, Settings › Integrations › Webhooks, I need a webhook to \`/api/croon-webhook\` on the site: Payload set to JSON, a signing secret of 16 characters or more, also in \`${WEBHOOK_SECRET_VARIABLE}\`, and the events \`record.published\`, \`record.unpublished\`, \`record.deleted\`, \`record.rewritten\`, and \`record.moved\`. Tell me when to add it.`,
          ...(netlify ? ['- Install `@netlify/cache`.'] : []),
        ]
      : []),
    ...(choice.framework === 'next'
      ? ['- The webhook needs Vercel, or a single `next start` server with a persistent disk.']
      : []),
    ...(choice.framework === 'other'
      ? ['- A browser-only app can read only public models, with no token.']
      : []),
    '- When done, run the build and tell me what you could not verify.',
    ...(files.length > 0 ? ['', '## Starting point', '', ...files] : []),
  ]
    .join('\n')
    .trimEnd()
}
