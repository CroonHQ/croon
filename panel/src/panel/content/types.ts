/** A record as the admin API returns it to editors: see https://croon.dev/docs/admin-api. */
export interface EditorRecord {
  id: string
  model: string
  status: 'draft' | 'published' | 'changed'
  /** Made up by Sample content, to try a site with, rather than written by a person. */
  sample: boolean
  /** The draft's languages; null when the record follows every language of the project. */
  locales: string[] | null
  draft: Record<string, unknown>
  published: Record<string, unknown> | null
  /** The published version's languages, as `locales`; null too while unpublished. */
  publishedLocales: string[] | null
  meta: {
    createdAt: string
    updatedAt: string
    /** The latest publication. */
    publishedAt: string | null
    /** The first publication; null for records published before it was stored. */
    firstPublishedAt: string | null
    /** The draft's version, which changes send back so a stale one is refused. */
    version: number
  }
}

/** A person, or an API token whose name only those who manage tokens see. */
export interface RecordEditor {
  type: 'user' | 'token'
  name: string | null
}

/** Who created and last edited a record; null once they no longer exist. */
export interface RecordEditors {
  createdBy: RecordEditor | null
  updatedBy: RecordEditor | null
}

/**
 * A record as another answer lists it (recent edits, links, an asset's
 * usage): without its values, with its title and its model's ID.
 */
export interface ListedRecord {
  record: Omit<EditorRecord, 'draft' | 'published'>
  title: string
  modelId: string
}

/** A record that links to another through a relation field. */
export type RecordLink = ListedRecord
