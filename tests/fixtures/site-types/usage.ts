/**
 * Uses the generated types of `croon.types.ts` as a site would, so the
 * project's TypeScript check proves the file compiles and types what the
 * Content API serves. `tests/Feature/SchemaTypesTest.php` keeps that file
 * equal to what the generator writes.
 */
import type {
  Blocks,
  Models,
  NewsRecord,
  RecordList,
  RecordResponse,
  SingletonResponse,
  Site,
  SyncResponse,
  WithFields,
  WithIncluded,
} from './croon.types'

/** Compiles only when both types are the same. */
type Same<A, B> = (<T>() => T extends A ? 1 : 2) extends <T>() => T extends B ? 1 : 2 ? true : never

export const checks: [
  Same<Models['news'], NewsRecord>,
  Same<NewsRecord['state'], 'draft' | 'in-review' | null>,
  Same<NewsRecord['tags'], Array<'red' | 'blue'>>,
  Same<NewsRecord['category'], string | null>,
  Same<NewsRecord['meta']['position'], number>,
  Same<Models['category']['meta'] extends { slugs: unknown } ? true : false, false>,
  Same<keyof WithFields<NewsRecord, 'title'>, 'id' | 'model' | 'meta' | 'title'>,
  Same<WithIncluded<NewsRecord, 'category'>['category'], Models['category'] | null>,
  Same<WithIncluded<NewsRecord, 'category'>['related'], string[]>,
  Same<Blocks['quote']['author'], string | null>,
] = [true, true, true, true, true, true, true, true, true, true]

export function titles(list: RecordList<NewsRecord>): string[] {
  return list.data.map((record) => record.title ?? record.meta.slugs.en ?? record.id)
}

export function head(response: RecordResponse<NewsRecord>): { title: string | null } {
  const { meta } = response.data.seo

  return { title: meta.tags.find((tag) => tag.property === 'og:title')?.content ?? meta.title }
}

export function heading(home: SingletonResponse<Models['home']>): string {
  return home.data?.heading ?? ''
}

export function languages(site: Site): string[] {
  return site.locales.filter((locale) => locale.status === 'public').map((locale) => locale.code)
}

/** A sync entry pairs each model's name with its record. */
export function synced(changes: SyncResponse): string[] {
  return changes.data.map((entry) => {
    if (entry.type === 'delete') return `- ${entry.id}`

    return entry.model === 'guide' ? `+ ${entry.record?.slug}` : `+ ${entry.model} ${entry.id}`
  })
}

/** Blocks narrow by `type`, and a link by its own. */
export function sectionText(section: NewsRecord['sections'][number]): string {
  if (section.type === 'hero') {
    const address =
      section.cta?.type === 'record'
        ? `/${section.cta.model}/${section.cta.slug}`
        : section.cta?.url

    return `${section.heading} ${address} ${section.image?.url}`
  }

  return section.type === 'quote'
    ? (section.text ?? '')
    : section.items.map((item) => item.text).join(' ')
}

/** With `include`, relations inside blocks are records, at any depth. */
export function authors(record: WithIncluded<NewsRecord, 'sections' | 'related'>): string[] {
  const names = record.sections.flatMap((section) => {
    if (section.type === 'hero') return []

    return section.type === 'quote'
      ? [section.author?.name]
      : section.items.map((item) => item.author?.name)
  })

  return [...names, ...record.related.map((related) => related.model)].filter(
    (name) => typeof name === 'string',
  )
}
