import type { LocationQuery } from 'vue-router'
import type { Asset, AssetFolder, AssetKind } from './types'

/** Levels folders nest at most, as the server allows (`AssetFolders::MAX_DEPTH`). */
export const MAX_FOLDER_DEPTH = 3

/**
 * What the library can be narrowed to by type: a kind of asset, or a
 * media type within one (ZIP archives among documents, SVG among images).
 */
export const MEDIA_FILTERS = [
  'image',
  'document',
  'video',
  'audio',
  'file',
  'archive',
  'svg',
] as const

export type MediaFilter = (typeof MEDIA_FILTERS)[number]

/** The `assets.list` input of a type filter. */
export function filterInput(filter: MediaFilter): { kinds?: AssetKind[]; types?: string[] } {
  switch (filter) {
    case 'archive':
      return { types: ['application/zip'] }
    case 'svg':
      return { types: ['image/svg+xml'] }
    default:
      return { kinds: [filter] }
  }
}

/** Whether an asset passes a type filter (any asset without one), as the server filters. */
export function matchesFilter(
  asset: Pick<Asset, 'kind' | 'mime'>,
  filter: MediaFilter | null,
): boolean {
  if (filter === null) return true

  const { kinds, types } = filterInput(filter)

  return (kinds?.includes(asset.kind) ?? true) && (types?.includes(asset.mime) ?? true)
}

/** Where the library is and what it shows, as its address keeps it. */
export interface LibraryView {
  /** The folder open, null for the root. */
  folder: string | null
  filter: MediaFilter | null
  unused: boolean
}

function single(value: LocationQuery[string] | undefined): string | null {
  const first = Array.isArray(value) ? value[0] : value

  return typeof first === 'string' && first !== '' ? first : null
}

/**
 * The view an address names (`?folder=…&type=svg&unused=1`); anything it
 * does not know reads as the default. A folder that no longer exists is
 * left for the page to check against the folders it has.
 */
export function viewFromQuery(query: LocationQuery): LibraryView {
  const filter = single(query.type)

  return {
    folder: single(query.folder),
    filter: MEDIA_FILTERS.find((known) => known === filter) ?? null,
    unused: single(query.unused) === '1',
  }
}

/** The address of a view, other parameters kept: the defaults need none. */
export function queryForView(query: LocationQuery, view: LibraryView): LocationQuery {
  const rest = { ...query }

  delete rest.folder
  delete rest.type
  delete rest.unused

  return {
    ...rest,
    ...(view.folder === null ? {} : { folder: view.folder }),
    ...(view.filter === null ? {} : { type: view.filter }),
    ...(view.unused ? { unused: '1' } : {}),
  }
}

/** The folders directly inside `parentId` (the top with null), in the server's order. */
export function childrenOf(
  folders: readonly AssetFolder[],
  parentId: string | null,
): AssetFolder[] {
  return folders.filter((folder) => folder.parentId === parentId)
}

/** The folder and its ancestors, from the top down; empty for the root or an unknown folder. */
export function ancestry(folders: readonly AssetFolder[], id: string | null): AssetFolder[] {
  const byId = new Map(folders.map((folder) => [folder.id, folder]))
  const lineage: AssetFolder[] = []

  for (
    let folder = id === null ? undefined : byId.get(id);
    folder && lineage.length <= folders.length;
    folder = folder.parentId === null ? undefined : byId.get(folder.parentId)
  ) {
    lineage.unshift(folder)
  }

  return lineage
}

/** The IDs of a folder's subfolders at any depth. */
export function descendantIds(folders: readonly AssetFolder[], id: string): Set<string> {
  const found = new Set<string>()
  let frontier = [id]

  while (frontier.length > 0) {
    const next = folders
      .filter((folder) => folder.parentId !== null && frontier.includes(folder.parentId))
      .map((folder) => folder.id)
      .filter((child) => !found.has(child))

    next.forEach((child) => found.add(child))
    frontier = next
  }

  return found
}

/** Levels a folder spans with its deepest subfolders: 1 without any. */
export function folderHeight(folders: readonly AssetFolder[], id: string): number {
  const start = folders.find((folder) => folder.id === id)?.depth ?? 1
  const deepest = Math.max(
    start,
    ...[...descendantIds(folders, id)].map(
      (child) => folders.find((folder) => folder.id === child)?.depth ?? start,
    ),
  )

  return deepest - start + 1
}

/**
 * Whether a folder may move into `target` (the top with null): not into
 * itself or a subfolder, not where it already is, and within the depth
 * limit with everything it holds.
 */
export function canMoveFolder(
  folders: readonly AssetFolder[],
  id: string,
  target: string | null,
): boolean {
  const folder = folders.find((item) => item.id === id)

  if (!folder || folder.parentId === target) return false
  if (target !== null && (target === id || descendantIds(folders, id).has(target))) return false

  const targetDepth =
    target === null ? 0 : (folders.find((item) => item.id === target)?.depth ?? MAX_FOLDER_DEPTH)

  return targetDepth + folderHeight(folders, id) <= MAX_FOLDER_DEPTH
}

/** Whether a new folder fits inside `parentId` (the top with null). */
export function canCreateIn(folders: readonly AssetFolder[], parentId: string | null): boolean {
  if (parentId === null) return true

  const parent = folders.find((folder) => folder.id === parentId)

  return parent !== undefined && parent.depth < MAX_FOLDER_DEPTH
}

/**
 * Whether a sibling inside `parentId` already has the name, ignoring case
 * and the spaces around it, as the server compares names; `exceptId` is
 * the folder being renamed.
 */
export function nameTaken(
  folders: readonly AssetFolder[],
  parentId: string | null,
  name: string,
  exceptId: string | null = null,
): boolean {
  const wanted = name.trim().toLowerCase()

  return childrenOf(folders, parentId).some(
    (folder) => folder.id !== exceptId && folder.name.toLowerCase() === wanted,
  )
}

/** The media type that marks a drag of the library's own assets or folders. */
export const DRAG_TYPE = 'application/x-croon-media'

/** What is being dragged inside the library: some assets, or one folder. */
export type LibraryDrag = { assets: string[] } | { folder: string }

/**
 * The assets a drag of `id` carries: every selected asset when it is one
 * of them, so a selection moves together; else that one alone.
 */
export function draggedAssets(id: string, selected: readonly string[]): string[] {
  return selected.includes(id) ? [...selected] : [id]
}

/** Whether a drag may drop into `target` (the root with null). */
export function canDropInto(
  folders: readonly AssetFolder[],
  drag: LibraryDrag | null,
  target: string | null,
): boolean {
  if (drag === null) return false
  if ('folder' in drag) return canMoveFolder(folders, drag.folder, target)

  return drag.assets.length > 0
}
