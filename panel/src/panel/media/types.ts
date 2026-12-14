import type { ListedRecord } from '../content/types'

/** What an asset is: see `AssetKind` on the server. */
export type AssetKind = 'image' | 'video' | 'audio' | 'document' | 'file'

export const ASSET_KINDS: AssetKind[] = ['image', 'video', 'audio', 'document', 'file']

export interface FocalPoint {
  x: number
  y: number
}

/** An asset of the media library, as `assets.list` and `assets.get` answer it. */
export interface Asset {
  id: string
  kind: AssetKind
  mime: string
  size: number
  /** The name it was uploaded with. */
  name: string
  /** Its stored file name: the uploaded one made safe, with the extension of its type. */
  file: string
  /** Paths from the installation's root, with the asset's revision. */
  url: string
  thumbnail: string | null
  width: number | null
  height: number | null
  focalPoint: FocalPoint | null
  alt: Record<string, string>
  title: Record<string, string>
  /** Formats of its derived sizes; empty when the server cannot process it. */
  formats: string[]
  /** The widest of its derived sizes; null when it has none. */
  maxDerivedWidth: number | null
  /** The virtual folder it is filed in; null for the library's root. */
  folder: string | null
  /** A sample file, which removing samples deletes once nothing uses it. */
  sample: boolean
  createdAt: string
  updatedAt: string
}

/** A virtual folder of the media library, as `assetFolders.list` answers it. */
export interface AssetFolder {
  id: string
  /** Null for a folder at the top. */
  parentId: string | null
  name: string
  /** Names from the top down to this folder. */
  path: string[]
  /** 1 at the top. */
  depth: number
  /** Assets it holds directly. */
  assets: number
  /** Folders it holds directly. */
  folders: number
}

/** A record that uses an asset, as `assets.usage` lists it. */
export type AssetLink = ListedRecord

export interface AssetUsage {
  links: AssetLink[]
  total: number
  /** Project settings that use it: `seo.favicon`, `seo.appleTouchIcon`, or `seo.locales.<code>.image`. */
  settings: string[]
}
