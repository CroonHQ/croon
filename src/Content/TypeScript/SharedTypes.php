<?php

declare(strict_types=1);

namespace Croon\Content\TypeScript;

/**
 * The TypeScript types every project shares: what the Content API serves
 * whatever the schema (assets, links, SEO, the site, and its answers,
 * those of the sync API included). They are written here
 * once, beside the generator, and follow `https://croon.dev/docs/content-api` › TypeScript types; the types
 * of a project's models come from its schema (`SiteTypes`). None of their
 * names ends in `Record`, `Block`, or `Expanded`, which the names made
 * from models do.
 */
final class SharedTypes
{
    public const string DECLARATIONS = <<<'TS'
        /** A record's dates, in UTC as ISO 8601. `updatedAt` is when the version read last changed, `publishedAt` its latest publication (null for a draft not published, which only previews read), and `firstPublishedAt` its first (null when it is not known). */
        export interface RecordMeta {
          createdAt: string
          updatedAt: string
          publishedAt: string | null
          firstPublishedAt: string | null
        }

        /** A record's slug in each language that has one, by language code. */
        export type Slugs = Partial<Record<Locale, string>>

        /** What a JSON field holds: any JSON value. */
        export type JsonValue = string | number | boolean | null | JsonValue[] | { [key: string]: JsonValue }

        /** What a location field holds. */
        export interface Coordinates {
          latitude: number
          longitude: number
        }

        /** A file of the media library. `width`, `height`, and `focalPoint` are an image's; `srcset` and `urlTemplate` those of an image the server can resize. */
        export interface Asset {
          id: string
          kind: 'image' | 'video' | 'audio' | 'document' | 'file'
          mime: string
          size: number
          name: string
          url: string
          width: number | null
          height: number | null
          alt: string | null
          title: string | null
          focalPoint: { x: number; y: number } | null
          /** Derived widths ready for `<source srcset>`, by media type such as `image/webp`. */
          srcset: Record<string, string> | null
          /** Builds other sizes: replace `{variant}` (`w640`, `w640-16x9`) and `{format}` (`webp`, `jpg`, `png`, `avif`). */
          urlTemplate: string | null
          /** With `placeholders=true`: a tiny version of the image, as a data URI, to show while it loads. Null until Croon makes it, and always for an image with transparency or one the server cannot resize. */
          placeholder?: string | null
        }

        /** A link to a path of the site, written as it is served. */
        export interface PathLink {
          type: 'path'
          url: string
        }

        /** A link to a web address. */
        export interface UrlLink {
          type: 'url'
          url: string
        }

        /** A link to a record: the site builds its address from the model and the slug. */
        export interface RecordLink<Model extends string = string> {
          type: 'record'
          record: string
          model: Model
          slug: string | null
          title: string | null
        }

        export type TwitterCard = 'summary' | 'summary_large_image'

        /** A `<meta>` tag of a page, ready for `useHead()` and the like. */
        export type MetaTag =
          | { name: string; property?: never; content: string }
          | { property: string; name?: never; content: string }

        /** What a page puts in its `<head>`, computed from the SEO field, the record, and the site's defaults. */
        export interface SeoMeta {
          title: string | null
          description: string | null
          image: Asset | null
          noIndex: boolean
          canonical: string | null
          locale: Locale
          twitterCard: TwitterCard
          tags: MetaTag[]
          links: Array<{ rel: 'canonical'; href: string }>
        }

        /** An SEO field: its own parts as stored, and `meta`, always present. */
        export interface Seo {
          title: string | null
          description: string | null
          image: Asset | null
          noIndex: boolean
          canonical: string | null
          twitterCard: TwitterCard | null
          meta: SeoMeta
        }

        /** An icon `<link>` tag of the site. */
        export interface SiteIcon {
          rel: 'icon' | 'apple-touch-icon'
          type: string
          sizes?: string
          href: string
        }

        /** The site's SEO defaults in one language. */
        export interface SiteSeo {
          locale: Locale
          siteName: string | null
          titleSuffix: string | null
          title: string | null
          description: string | null
          image: Asset | null
          favicon: Asset | null
          appleTouchIcon: Asset | null
          icons: SiteIcon[]
          siteUrl: string | null
          noIndex: boolean
          twitter: string | null
          facebookAppId: string | null
          profiles: string[]
        }

        /** The answer of `GET /api/content`. */
        export interface Site {
          primaryLocale: Locale
          locales: Array<{ code: Locale; name: string; status: 'public' | 'hidden' }>
          seo: SiteSeo
        }

        /** The answer of `GET /api/content/{model}` for a collection. */
        export interface RecordList<T> {
          data: T[]
          meta: { total: number; limit: number; offset: number }
        }

        /** The answer of `GET /api/content/{model}/{id}`. */
        export interface RecordResponse<T> {
          data: T
        }

        /** The answer of `GET /api/content/{model}` for a singleton: null while it has no record to show. */
        export interface SingletonResponse<T> {
          data: T | null
        }

        /** One entry of `GET /api/sync`: what a record is now. An `upsert` carries its `record` unless the request asked for `payload=minimal`. */
        export type SyncEntry<T extends { model: string } = Models[keyof Models]> = T extends unknown
          ? { type: 'upsert'; id: string; model: T['model']; record?: T } | { type: 'delete'; id: string; model: T['model'] }
          : never

        /** The answer of `GET /api/sync`: follow `cursor` while `hasMore` is true, and keep the last one. */
        export interface SyncResponse<T extends { model: string } = Models[keyof Models]> {
          data: Array<SyncEntry<T>>
          meta: { cursor: string; hasMore: boolean; schemaChanged: boolean; snapshot: boolean; locale: Locale }
        }

        /** A record read with `fields`: the record's type, then the fields named in `fields`. `id`, `model`, and `meta` always come. */
        export type WithFields<T, K extends keyof T> = Pick<T, K | Extract<keyof T, 'id' | 'model' | 'meta'>>
        TS;
}
