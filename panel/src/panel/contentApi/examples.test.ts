import { describe, expect, it } from 'vitest'
import type { Field, Locale, Model } from '../schema/types'
import { apiExamples, exampleCode, hasCode, queryString, type ApiExample } from './examples'

function field(apiKey: string, type: Field['type'], extra: Partial<Field> = {}): Field {
  return {
    id: `f_${apiKey}`,
    apiKey,
    type,
    label: apiKey,
    required: false,
    localized: false,
    default: null,
    settings: {},
    validations: {},
    presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
    ...extra,
  }
}

function model(extra: Partial<Model> = {}): Model {
  return {
    id: 'm_news',
    apiKey: 'news',
    kind: 'collection',
    label: 'News',
    description: '',
    publicRead: false,
    fields: [
      field('body', 'longText'),
      field('title', 'text', { localized: true }),
      field('state', 'select', {
        settings: { options: [{ value: 'done', label: 'Done' }] },
      }),
      field('featured', 'boolean'),
      field('slug', 'slug'),
    ],
    ...extra,
  }
}

const locales: Locale[] = [
  { code: 'ca', name: 'Català', status: 'public' },
  { code: 'es', name: 'Español', status: 'hidden' },
  { code: 'en', name: 'English', status: 'public' },
]
const base = 'https://cms.example.com/site'

function find(examples: ApiExample[], kind: ApiExample['kind']): ApiExample {
  const example = examples.find((item) => item.kind === kind)

  if (!example) throw new Error(`No ${kind} example`)

  return example
}

describe('apiExamples', () => {
  it('lists, filters, sorts in a public language, and finds by slug', () => {
    const examples = apiExamples(model(), locales)

    expect(examples.map((example) => [example.kind, queryString(example.parameters)])).toEqual([
      ['list', 'limit=10&offset=0'],
      ['filter', 'filter%5Bstate%5D=done'],
      ['sort', 'sort=title&locale=en&limit=10'],
      ['slug', 'filter%5Bslug%5D=hello-world&limit=1'],
    ])
  })

  it('filters by a boolean without a select, or else by any field having a value', () => {
    const withBoolean = model({ fields: [field('title', 'text'), field('featured', 'boolean')] })
    const plain = model({ fields: [field('body', 'longText'), field('price', 'number')] })

    expect(find(apiExamples(withBoolean, locales), 'filter').parameters).toEqual([
      ['filter[featured]', 'true'],
    ])
    expect(find(apiExamples(plain, locales), 'filter').parameters).toEqual([
      ['filter[price][exists]', 'true'],
    ])
  })

  it('leaves out what the model cannot do', () => {
    const examples = apiExamples(
      model({ fields: [field('body', 'longText')] }),
      locales.slice(0, 1),
    )

    expect(examples.map((example) => example.kind)).toEqual(['list', 'sort'])
    expect(find(examples, 'sort').parameters).toEqual([
      ['sort', '-publishedAt'],
      ['locale', 'ca'],
      ['limit', '10'],
    ])
  })

  it('never asks for a hidden language, and asks for none without a public one', () => {
    const hiddenOnly: Locale[] = [{ code: 'es', name: 'Español', status: 'hidden' }]
    const primaryOnly: Locale[] = [
      { code: 'ca', name: 'Català', status: 'public' },
      { code: 'es', name: 'Español', status: 'hidden' },
    ]

    expect(find(apiExamples(model(), hiddenOnly), 'sort').parameters).toEqual([
      ['sort', 'title'],
      ['limit', '10'],
    ])
    expect(find(apiExamples(model(), hiddenOnly), 'sort').locale).toBeUndefined()
    expect(find(apiExamples(model(), primaryOnly), 'sort').locale).toBe('ca')
  })

  it('sorts by the title field when it can sort', () => {
    const titled = model({
      titleField: 'f_name',
      fields: [field('heading', 'text'), field('name', 'email')],
    })

    expect(find(apiExamples(titled, locales), 'sort').field?.apiKey).toBe('name')
  })

  it('gives a singleton its record only, and blocks nothing', () => {
    expect(apiExamples(model({ kind: 'singleton' }), locales)).toEqual([
      { kind: 'singleton', parameters: [] },
    ])
    expect(apiExamples(model({ kind: 'block' }), locales)).toEqual([])
  })
})

describe('exampleCode', () => {
  const slug = find(apiExamples(model(), locales), 'slug')

  it('writes curl with the token from the environment', () => {
    expect(exampleCode(slug, model(), 'curl', base)).toBe(
      [
        "curl -G 'https://cms.example.com/site/api/content/news' \\",
        "  --data-urlencode 'filter[slug]=hello-world' \\",
        "  --data-urlencode 'limit=1' \\",
        '  -H "Authorization: Bearer $CROON_CONTENT_TOKEN"',
      ].join('\n'),
    )
  })

  it('omits the token for public models', () => {
    const open = model({ publicRead: true })

    expect(exampleCode(slug, open, 'curl', base)).not.toContain('Authorization')
    expect(exampleCode(slug, open, 'fetch', base)).not.toContain('Authorization')
    expect(exampleCode(slug, open, 'astro', base)).not.toContain('Authorization')
    expect(exampleCode(slug, open, 'next', base)).toContain('next: { revalidate: 60 },')
    expect(exampleCode(slug, open, 'nuxt', base)).toBe(
      [
        "const { data } = await useFetch('https://cms.example.com/site/api/content/news', {",
        '  query: {',
        "    'filter[slug]': 'hello-world',",
        '    limit: 1,',
        '  },',
        '})',
      ].join('\n'),
    )
  })

  it('writes fetch with the token from process.env', () => {
    expect(exampleCode(slug, model(), 'fetch', base)).toBe(
      [
        'const params = new URLSearchParams({',
        "  'filter[slug]': 'hello-world',",
        "  limit: '1',",
        '})',
        'const response = await fetch(`https://cms.example.com/site/api/content/news?${params}`, {',
        '  headers: { Authorization: `Bearer ${process.env.CROON_CONTENT_TOKEN}` },',
        '})',
        'if (!response.ok) throw new Error(`HTTP ${response.status}`)',
        'const { data } = await response.json()',
      ].join('\n'),
    )
  })

  it('reads the token in Astro frontmatter as a server secret of astro:env', () => {
    const code = exampleCode(slug, model(), 'astro', base) ?? ''

    expect(code.startsWith('---\n')).toBe(true)
    expect(code.endsWith('\n---')).toBe(true)
    expect(code).toContain("import { CROON_CONTENT_TOKEN } from 'astro:env/server'")
    expect(code).toContain('Authorization: `Bearer ${CROON_CONTENT_TOKEN}`')
    expect(code).not.toContain('import.meta.env')
  })

  it('writes a Next.js server component that revalidates every minute', () => {
    expect(exampleCode(slug, model(), 'next', base)).toBe(
      [
        '// app/news/page.tsx: a server component',
        'export default async function Page() {',
        '  const params = new URLSearchParams({',
        "    'filter[slug]': 'hello-world',",
        "    limit: '1',",
        '  })',
        '  const response = await fetch(`https://cms.example.com/site/api/content/news?${params}`, {',
        '    headers: { Authorization: `Bearer ${process.env.CROON_CONTENT_TOKEN}` },',
        '    next: { revalidate: 60 },',
        '  })',
        '  if (!response.ok) throw new Error(`HTTP ${response.status}`)',
        '  const { data } = await response.json()',
        '',
        '  return <pre>{JSON.stringify(data, null, 2)}</pre>',
        '}',
      ].join('\n'),
    )
    expect(exampleCode(slug, model({ publicRead: true }), 'next', base)).not.toContain(
      'Authorization',
    )
  })

  it('writes a Vue component that fetches when mounted, for public models', () => {
    const open = model({ publicRead: true })

    expect(exampleCode(slug, open, 'vue', base)).toBe(
      [
        '<script setup lang="ts">',
        "import { onMounted, ref } from 'vue'",
        '',
        'const data = ref<unknown>(null)',
        'const loading = ref(true)',
        'const error = ref<string | null>(null)',
        '',
        'onMounted(async () => {',
        '  try {',
        '    const params = new URLSearchParams({',
        "      'filter[slug]': 'hello-world',",
        "      limit: '1',",
        '    })',
        '    const response = await fetch(`https://cms.example.com/site/api/content/news?${params}`)',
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
      ].join('\n'),
    )
  })

  it('writes a React component that fetches in an effect and aborts on cleanup', () => {
    const code = exampleCode(slug, model({ publicRead: true }), 'react', base) ?? ''

    expect(code).toContain("import { useEffect, useState } from 'react'")
    expect(code).toContain('export function News() {')
    expect(code).toContain('const controller = new AbortController()')
    expect(code).toContain(
      'fetch(`https://cms.example.com/site/api/content/news?${params}`, { signal: controller.signal })',
    )
    expect(code).toContain('return () => controller.abort()')
    expect(code).not.toContain('Authorization')
  })

  it('writes a Svelte component for public models', () => {
    const code = exampleCode(slug, model({ publicRead: true }), 'svelte', base) ?? ''

    expect(code).toContain('<script lang="ts">')
    expect(code).toContain('const params = new URLSearchParams({')
    expect(code).toContain('{#await request}')
    expect(code).toContain('{:catch error}')
    expect(code).not.toContain('Authorization')
  })

  it('writes an Angular component for public models', () => {
    const code = exampleCode(slug, model({ publicRead: true }), 'angular', base) ?? ''

    expect(code).toContain("import { httpResource } from '@angular/common/http'")
    expect(code).toContain("selector: 'app-news',")
    expect(code).toContain('export class News {')
    expect(code).toContain("      'filter[slug]': 'hello-world',\n      limit: 1,")
    expect(code).not.toContain('Authorization')
  })

  it('names an Angular selector in kebab case', () => {
    const posts = model({ apiKey: 'blogPosts', publicRead: true })

    expect(exampleCode(slug, posts, 'angular', base)).toContain("selector: 'app-blog-posts',")
  })

  it('asks Angular for a plain address without parameters', () => {
    const home = model({ apiKey: 'home', kind: 'singleton', publicRead: true })
    const single = find(apiExamples(home, locales), 'singleton')

    expect(exampleCode(single, home, 'angular', base)).toContain(
      "httpResource<{ data: unknown }>(() => 'https://cms.example.com/site/api/content/home')",
    )
  })

  it('keeps the SvelteKit token in a private variable read by a server load', () => {
    const code = exampleCode(slug, model(), 'sveltekit', base) ?? ''

    expect(code).toContain('export const variables = defineEnvVars({ CROON_CONTENT_TOKEN: {} })')
    expect(code).toContain("import { CROON_CONTENT_TOKEN } from '$app/env/private'")
    expect(code).toContain('// src/routes/news/+page.server.ts: runs on the server')
    expect(code).toContain('headers: { Authorization: `Bearer ${CROON_CONTENT_TOKEN}` },')
    expect(code).toContain('  return { data }')
  })

  it('leaves the private variable out of SvelteKit for public models', () => {
    const code = exampleCode(slug, model({ publicRead: true }), 'sveltekit', base) ?? ''

    expect(code).not.toContain('defineEnvVars')
    expect(code).not.toContain('Authorization')
  })

  it('has no browser code for models that are not public', () => {
    for (const format of ['vue', 'react', 'svelte', 'angular'] as const) {
      expect(hasCode(model(), format)).toBe(false)
      expect(hasCode(model({ publicRead: true }), format)).toBe(true)
      expect(exampleCode(slug, model(), format, base)).toBeNull()
    }

    expect(hasCode(model(), 'nuxt')).toBe(true)
    expect(hasCode(model(), 'sveltekit')).toBe(true)
  })

  it('keeps the Nuxt token in the server-side runtime config', () => {
    const code = exampleCode(slug, model(), 'nuxt', base) ?? ''

    expect(code).toContain('runtimeConfig: { croonContentToken: process.env.CROON_CONTENT_TOKEN }')
    expect(code).toContain(
      '// server/api/news.get.ts: anyone who can reach the site can read this content through it',
    )
    expect(code).toContain('export default defineEventHandler((event) => {')
    expect(code).toContain(
      '  // At runtime, NUXT_CROON_CONTENT_TOKEN overrides the value set at build time',
    )
    expect(code).toContain('const { croonContentToken } = useRuntimeConfig(event)')
    expect(code).toContain('headers: { Authorization: `Bearer ${croonContentToken}` }')
    expect(code).toContain("const { data } = await useFetch('/api/news')")
    expect(code).toContain("      'filter[slug]': 'hello-world',\n      limit: 1,")
  })

  it('writes numbers and booleans in query objects as themselves, and text quoted', () => {
    const open = model({ publicRead: true })
    const typed: ApiExample = {
      kind: 'filter',
      parameters: [
        ['filter[featured]', 'true'],
        ['filter[price][gte]', '10.5'],
        ['filter[code]', '007'],
        ['offset', '0'],
        ['filter[size]', '1.50'],
        ['filter[delta]', '-0'],
        ['filter[serial]', '12345678901234567890'],
        ['filter[ratio]', 'Infinity'],
        ['filter[label]', ''],
      ],
    }
    const nuxt = exampleCode(typed, open, 'nuxt', base) ?? ''

    expect(nuxt).toContain("    'filter[featured]': true,")
    expect(nuxt).toContain("    'filter[price][gte]': 10.5,")
    expect(nuxt).toContain("    'filter[code]': '007',")
    expect(nuxt).toContain('    offset: 0,')
    expect(nuxt).toContain("    'filter[size]': '1.50',")
    expect(nuxt).toContain("    'filter[delta]': '-0',")
    expect(nuxt).toContain("    'filter[serial]': '12345678901234567890',")
    expect(nuxt).toContain("    'filter[ratio]': 'Infinity',")
    expect(nuxt).toContain("    'filter[label]': '',")
    // URLSearchParams takes only text in TypeScript.
    expect(exampleCode(typed, open, 'fetch', base)).toContain("  offset: '0',")
  })

  it('fetches a singleton without parameters', () => {
    const home = model({ apiKey: 'home', kind: 'singleton', publicRead: true })
    const single = find(apiExamples(home, locales), 'singleton')

    expect(exampleCode(single, home, 'curl', base)).toBe(
      "curl 'https://cms.example.com/site/api/content/home'",
    )
    expect(exampleCode(single, home, 'fetch', base)).toBe(
      [
        "const response = await fetch('https://cms.example.com/site/api/content/home')",
        'if (!response.ok) throw new Error(`HTTP ${response.status}`)',
        'const { data } = await response.json()',
      ].join('\n'),
    )
  })

  it('quotes values for the shell and for JavaScript', () => {
    const quoted: ApiExample = { kind: 'filter', parameters: [['filter[name]', "it's"]] }

    expect(exampleCode(quoted, model(), 'curl', base)).toContain(
      "--data-urlencode 'filter[name]=it'\\''s'",
    )
    expect(exampleCode(quoted, model(), 'fetch', base)).toContain("'filter[name]': 'it\\'s',")
  })
})
