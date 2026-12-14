import { describe, expect, it } from 'vitest'
import type { Field, Locale, Model } from '../schema/types'
import {
  agentPrompt,
  environmentFile,
  previewFiles,
  recipeFiles,
  type SiteChoice,
} from './siteRecipes'

function field(apiKey: string, type: Field['type']): Field {
  return { id: `f_${apiKey}`, apiKey, type, label: apiKey } as Field
}

const news = {
  id: 'm_news',
  apiKey: 'news',
  kind: 'collection',
  label: 'News',
  publicRead: false,
  titleField: 'f_headline',
  fields: [field('headline', 'text'), field('address', 'slug')],
} as Model
const notes = {
  ...news,
  id: 'm_notes',
  apiKey: 'notes',
  titleField: undefined,
  fields: [field('subject', 'text')],
} as Model
const home = { ...news, id: 'm_home', apiKey: 'home', kind: 'singleton' } as Model
const locales = [
  { code: 'ca', name: 'Català', status: 'public' },
  { code: 'en', name: 'English', status: 'hidden' },
] as Locale[]
const BASE = 'https://cms.example.com'

const nuxt = (recipe: SiteChoice['recipe'], host: SiteChoice['host'] = 'vercel'): SiteChoice => ({
  framework: 'nuxt',
  recipe,
  host,
})
const astro: SiteChoice = { framework: 'astro', recipe: 'static', host: 'vercel' }
const next: SiteChoice = { framework: 'next', recipe: 'static', host: 'vercel' }
const svelteKit: SiteChoice = { framework: 'sveltekit', recipe: 'static', host: 'vercel' }
const other: SiteChoice = { framework: 'other', recipe: 'static', host: 'vercel' }
const paths = (choice: SiteChoice): string[] => recipeFiles(choice, news).map((file) => file.path)
const code = (choice: SiteChoice, path: string): string =>
  recipeFiles(choice, news).find((file) => file.path === path)?.code ?? ''

describe('environmentFile', () => {
  it('names the address and a placeholder until a token exists', () => {
    expect(environmentFile(BASE, nuxt('static'))).toBe(
      `CROON_URL=${BASE}\nCROON_CONTENT_TOKEN=crt_your_content_token`,
    )
  })

  it('holds a token just created', () => {
    expect(environmentFile(BASE, astro, 'crt_secret')).toContain('CROON_CONTENT_TOKEN=crt_secret')
  })

  it('adds what purging needs on each host', () => {
    const vercel = environmentFile(BASE, nuxt('isr', 'vercel'))
    const netlify = environmentFile(BASE, nuxt('isr', 'netlify'))

    expect(vercel).toContain('CROON_WEBHOOK_SECRET=')
    expect(vercel).toContain('VERCEL_BYPASS_TOKEN=')
    expect(netlify).toContain('CROON_WEBHOOK_SECRET=')
    expect(netlify).not.toContain('VERCEL_BYPASS_TOKEN')
  })

  it('asks Next.js for the webhook secret alone', () => {
    const file = environmentFile(BASE, next)

    expect(file).toContain('CROON_WEBHOOK_SECRET=')
    expect(file).not.toContain('VERCEL_BYPASS_TOKEN')
  })
})

describe('recipeFiles', () => {
  it('builds a static site from the model and its slug', () => {
    expect(paths(nuxt('static'))).toEqual([
      'nuxt.config.ts',
      'server/utils/croon.ts',
      'server/api/news/index.get.ts',
      'server/api/news/[address].get.ts',
      'app/app.vue',
      'app/pages/news/index.vue',
      'app/pages/news/[address].vue',
    ])
    expect(code(nuxt('static'), 'nuxt.config.ts')).toContain("routes: ['/news']")
    expect(code(nuxt('static'), 'server/api/news/[address].get.ts')).toContain(
      "'filter[address]': value",
    )
    expect(code(nuxt('static'), 'app/pages/news/index.vue')).toContain('{{ record.headline }}')
  })

  it('addresses records by ID without a slug field', () => {
    const files = recipeFiles(nuxt('static'), notes)

    expect(files.map((file) => file.path)).toContain('app/pages/notes/[id].vue')
    expect(files.find((file) => file.path === 'server/api/notes/[id].get.ts')?.code).toContain(
      '`notes/${id}`',
    )
  })

  it('falls back to a sample without a collection', () => {
    for (const model of [undefined, home]) {
      expect(recipeFiles(nuxt('static'), model).map((file) => file.path)).toContain(
        'app/pages/articles/[slug].vue',
      )
    }
  })

  it('reads the sync API and keeps its copy in the build cache', () => {
    const sync = code(nuxt('sync'), 'server/utils/croon-sync.ts')

    expect(paths(nuxt('sync'))).not.toContain('server/utils/croon.ts')
    expect(sync).toContain('/api/sync')
    expect(sync).toContain('node_modules/.cache/croon/content.json')
    expect(sync).toContain('response.status === 410')
    expect(sync).toContain('meta.schemaChanged')
  })

  it('lists a synced model in the order editors gave it', () => {
    const ordered = { ...news, defaultOrder: { by: 'manual' } } as Model
    const list = (model: Model): string =>
      recipeFiles(nuxt('sync'), model).find((file) => file.path === 'server/api/news/index.get.ts')
        ?.code ?? ''

    expect(list(ordered)).toContain('.sort((a, b) => position(a.meta) - position(b.meta))')
    expect(list(news)).not.toContain('position')
  })

  it('revalidates pages by address on Vercel', () => {
    const choice = nuxt('isr', 'vercel')
    const webhook = code(choice, 'server/api/croon-webhook.post.ts')

    expect(code(choice, 'nuxt.config.ts')).toContain(
      "'/news/**': { isr: { expiration: 3600, allowQuery: [] } }",
    )
    expect(code(choice, 'nuxt.config.ts')).toContain('bypassToken')
    expect(webhook).toContain("'x-prerender-revalidate'")
    expect(webhook).toContain('timingSafeEqual')
    // Comparing text lengths lets a forged non-ASCII signature make the check throw.
    expect(webhook).toContain('expectedBytes.length === signatureBytes.length')
    expect(webhook).not.toContain('expected.length === signature.length')
    expect(webhook).toContain('throw createError({ statusCode: 401 })')
  })

  it('purges pages by tag on Netlify', () => {
    const choice = nuxt('isr', 'netlify')

    expect(code(choice, 'nuxt.config.ts')).not.toContain('bypassToken')
    expect(code(choice, 'nuxt.config.ts')).toContain("'/news/**': { isr: 3600 }")
    expect(code(choice, 'server/api/croon-webhook.post.ts')).toContain('purgeCache')
    expect(code(choice, 'app/pages/news/[address].vue')).toContain('Netlify-Cache-Tag')
  })

  it('fails the page when the content cannot be read', () => {
    expect(code(nuxt('static'), 'app/pages/news/index.vue')).toContain(
      'throw createError({ statusCode: 500, fatal: true })',
    )
    expect(code(nuxt('static'), 'app/pages/news/[address].vue')).toContain(
      'statusCode: error.value.statusCode === 404 ? 404 : 500',
    )
  })

  it('stops the build early when a variable is missing, but not on install', () => {
    for (const recipe of ['static', 'sync', 'isr'] as const) {
      const config = code(nuxt(recipe), 'nuxt.config.ts')

      expect(config).toContain("['CROON_URL', 'CROON_CONTENT_TOKEN']")
      expect(config).toContain('if (nuxt.options._prepare) return')
    }
  })

  it('tags pages only on Netlify', () => {
    expect(code(nuxt('isr', 'vercel'), 'app/pages/news/index.vue')).not.toContain('Netlify')
    expect(code(nuxt('static'), 'app/pages/news/index.vue')).not.toContain('Netlify')
  })

  it('builds an Astro site with static paths and its variables as server secrets', () => {
    const page = code(astro, 'src/pages/news/[address].astro')

    expect(paths(astro)).toEqual([
      'astro.config.mjs',
      'src/lib/croon.ts',
      'src/pages/news/index.astro',
      'src/pages/news/[address].astro',
    ])
    expect(code(astro, 'astro.config.mjs')).toContain(
      "CROON_CONTENT_TOKEN: envField.string({ context: 'server', access: 'secret' }),",
    )
    expect(code(astro, 'astro.config.mjs')).toContain('validateSecrets: true')
    expect(code(astro, 'src/lib/croon.ts')).toContain(
      "import { CROON_CONTENT_TOKEN, CROON_URL } from 'astro:env/server'",
    )
    expect(code(astro, 'src/lib/croon.ts')).not.toContain('import.meta.env')
    expect(code(astro, 'src/lib/croon.ts')).toContain('filter[address]=')
    expect(page).toContain('getStaticPaths')
    expect(page).toContain("const record = await croonRecord('news', Astro.params.address)")
    expect(page).not.toContain('Astro.props')
    expect(code(astro, 'src/pages/news/index.astro')).toContain(
      '.filter((record) => record.address)',
    )
  })

  it('builds a Next.js site that a signed webhook refreshes', () => {
    const webhook = code(next, 'src/app/api/croon-webhook/route.ts')

    expect(paths(next)).toEqual([
      'next.config.ts',
      'src/lib/croon.ts',
      'src/app/news/page.tsx',
      'src/app/news/[address]/page.tsx',
      'src/app/api/croon-webhook/route.ts',
    ])
    expect(code(next, 'src/lib/croon.ts')).toContain(
      'next: { tags: [`croon-${model}`], revalidate: 3600 }',
    )
    expect(code(next, 'src/lib/croon.ts')).toContain('filter[address]=')
    expect(code(next, 'src/app/news/[address]/page.tsx')).toContain('generateStaticParams')
    expect(code(next, 'src/app/news/[address]/page.tsx')).not.toContain("'none'")
    expect(code(next, 'src/app/news/[address]/page.tsx')).toContain("from '../../../lib/croon'")
    expect(code(next, 'src/app/news/page.tsx')).toContain('.filter((record) => record.address)')
    expect(code(next, 'next.config.ts')).toContain('cacheComponents: false')
    // Partial Prefetching needs Cache Components, so it has nothing to turn off here.
    expect(code(next, 'next.config.ts')).not.toContain('partialPrefetching')
    expect(webhook).toContain("revalidateTag('croon-news', { expire: 0 })")
    expect(webhook).toContain('timingSafeEqual')
    // Comparing text lengths lets a forged non-ASCII signature make the check throw.
    expect(webhook).toContain('expectedBytes.length === signatureBytes.length')
    expect(webhook).not.toContain('expected.length === signature.length')
    expect(webhook).toContain("event === 'events.omitted'")
    // A webhook set to an empty body is told so instead of failing to parse it.
    expect(webhook).toContain('{ status: 400 }')
  })

  it('reads an Astro record by ID without a slug field', () => {
    const files = recipeFiles(astro, notes)

    expect(files.map((file) => file.path)).toContain('src/pages/notes/[id].astro')
    expect(files.find((file) => file.path === 'src/lib/croon.ts')?.code).toContain(
      '`${model}/${encodeURIComponent(value)}`',
    )
  })

  it('reads a Next.js record by ID without a slug field', () => {
    const files = recipeFiles(next, notes)

    expect(files.map((file) => file.path)).toContain('src/app/notes/[id]/page.tsx')
    expect(files.find((file) => file.path === 'src/lib/croon.ts')?.code).toContain(
      '`${model}/${encodeURIComponent(value)}`',
    )
  })

  it('builds a prerendered SvelteKit site that keeps the token on the server', () => {
    expect(paths(svelteKit)).toEqual([
      'vite.config.ts',
      'src/routes/+layout.ts',
      'src/env.ts',
      'src/lib/server/croon.ts',
      'src/routes/news/+page.server.ts',
      'src/routes/news/+page.svelte',
      'src/routes/news/[address]/+page.server.ts',
      'src/routes/news/[address]/+page.svelte',
    ])
    expect(code(svelteKit, 'src/env.ts')).toContain('defineEnvVars')
    expect(code(svelteKit, 'src/lib/server/croon.ts')).toContain("from '$app/env/private'")
    expect(code(svelteKit, 'src/routes/news/+page.server.ts')).toContain(
      "from '../../lib/server/croon'",
    )
    expect(code(svelteKit, 'src/routes/news/[address]/+page.server.ts')).toContain('entries()')
    expect(code(svelteKit, 'vite.config.ts')).toContain("handleUnseenRoutes: 'ignore'")
    expect(code(svelteKit, 'src/routes/+layout.ts')).toContain('export const prerender = true')
    expect(code(svelteKit, 'src/routes/news/[address]/+page.server.ts')).toContain('error(404)')
  })

  it('reads a SvelteKit record by ID without a slug field', () => {
    const files = recipeFiles(svelteKit, notes)

    expect(files.map((file) => file.path)).toContain('src/routes/notes/[id]/+page.svelte')
    expect(files.find((file) => file.path === 'src/lib/server/croon.ts')?.code).toContain(
      '`${model}/${encodeURIComponent(value)}`',
    )
  })

  it('has no files for another framework', () => {
    expect(recipeFiles(other, news)).toEqual([])
  })

  it('never writes a secret into a recipe', () => {
    for (const choice of [nuxt('static'), nuxt('sync'), nuxt('isr'), next, svelteKit, astro]) {
      expect(JSON.stringify(recipeFiles(choice, news))).not.toContain('crt_')
    }
  })
})

describe('previewFiles', () => {
  const files = previewFiles()
  const file = (path: string): string => files.find((item) => item.path === path)?.code ?? ''

  it('hands out the entry route, the exit route, and the fetch helper', () => {
    expect(files.map((item) => item.path)).toEqual([
      'server/api/preview.get.ts',
      'server/api/preview-exit.get.ts',
      'server/utils/croon.ts',
    ])
  })

  it('checks the token against the Content API before keeping it for an hour', () => {
    const entry = file('server/api/preview.get.ts')

    expect(entry).toContain('${croonUrl}/api/content`')
    expect(entry).toContain('Bearer ${token}')
    expect(entry).toContain('httpOnly: true')
    expect(entry).toContain('maxAge: 3600')
    expect(entry).toContain('recordPath(model, slug, locale)')
    expect(entry).toContain("token?.startsWith('crp_')")
    expect(entry).toContain('if (!/^\\/(?![/\\\\])/.test(path))')
  })

  it('ends the preview by deleting the same cookie the entry route sets', () => {
    expect(file('server/api/preview-exit.get.ts')).toContain("deleteCookie(event, 'croon_preview'")
    expect(file('server/api/preview.get.ts')).toContain("setCookie(event, 'croon_preview'")
  })

  it('makes the fetch helper read drafts with the cookie, and the content token without it', () => {
    const helper = file('server/utils/croon.ts')

    expect(helper).toContain("getCookie(event, 'croon_preview')")
    expect(helper).toContain("preview: 'true'")
    expect(helper).toContain('preview ?? croonContentToken')
    expect(helper).not.toBe(code(nuxt('static'), 'server/utils/croon.ts'))
  })

  it('leaves the recipe helper reading the content token alone', () => {
    expect(code(nuxt('static'), 'server/utils/croon.ts')).not.toContain('croon_preview')
  })
})

describe('agentPrompt', () => {
  const prompt = agentPrompt(BASE, nuxt('sync'), [news, home], locales, news)

  it('describes the installation, its models, and the recipe', () => {
    expect(prompt).toContain(`Address: ${BASE}`)
    expect(prompt).toContain('`news` (collection): headline (text), address (slug)')
    expect(prompt).toContain('`home` (singleton)')
    expect(prompt).toContain('Languages: ca.')
    expect(prompt).toContain('### server/utils/croon-sync.ts')
  })

  it('says where the types of the content come from', () => {
    expect(prompt).toContain('`croon.types.ts`')
    expect(prompt).toContain('`schema.types`')
  })

  it('asks for the secrets instead of holding them', () => {
    expect(prompt).toContain('`CROON_CONTENT_TOKEN`')
    expect(prompt).not.toContain('crt_')
  })

  it('names what ISR needs besides the recipe', () => {
    const isr = agentPrompt(BASE, nuxt('isr', 'netlify'), [news], locales, news)

    expect(isr).toContain('`CROON_WEBHOOK_SECRET`')
    expect(isr).toContain('`record.unpublished`')
    expect(isr).toContain('Install `@netlify/cache`')
  })

  it('names the webhook Next.js needs', () => {
    const prompt = agentPrompt(BASE, next, [news], locales, news)

    expect(prompt).toContain('Connect this Next.js site')
    expect(prompt).toContain('`CROON_WEBHOOK_SECRET`')
    expect(prompt).toContain('`record.deleted`')
    // A reorder refreshes the lists too.
    expect(prompt).toContain('`record.moved`')
    expect(prompt).not.toContain('@netlify/cache')
  })

  it('describes another framework without a starting point', () => {
    const prompt = agentPrompt(BASE, other, [news], locales, news)

    expect(prompt).toContain('Connect this site to its Croon CMS.')
    expect(prompt).toContain('A browser-only app can read only public models')
    expect(prompt).toContain('`Authorization: Bearer `')
    expect(prompt).not.toContain('Adapt the pages below')
    expect(prompt).not.toContain('## Starting point')
  })

  it('says when there are no models yet', () => {
    expect(agentPrompt(BASE, astro, [], [], undefined)).toContain('None yet')
  })
})
