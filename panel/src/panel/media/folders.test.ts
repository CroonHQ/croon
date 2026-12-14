import { describe, expect, it } from 'vitest'
import {
  ancestry,
  canCreateIn,
  canDropInto,
  canMoveFolder,
  childrenOf,
  descendantIds,
  draggedAssets,
  filterInput,
  folderHeight,
  matchesFilter,
  nameTaken,
  queryForView,
  viewFromQuery,
} from './folders'
import type { AssetFolder } from './types'

function folder(id: string, parentId: string | null, depth: number, name = id): AssetFolder {
  return { id, parentId, name, path: [], depth, assets: 0, folders: 0 }
}

// brand › logos › dark, brand › icons, and photos at the top.
const folders = [
  folder('brand', null, 1, 'Brand'),
  folder('icons', 'brand', 2, 'Icons'),
  folder('logos', 'brand', 2, 'Logos'),
  folder('dark', 'logos', 3, 'Dark'),
  folder('photos', null, 1, 'Photos'),
]

describe('the library view in the address', () => {
  it('reads the folder, type, and unused filter, ignoring what it does not know', () => {
    expect(viewFromQuery({ folder: 'brand', type: 'svg', unused: '1' })).toEqual({
      folder: 'brand',
      filter: 'svg',
      unused: true,
    })
    expect(viewFromQuery({ type: 'font', unused: 'yes', folder: '' })).toEqual({
      folder: null,
      filter: null,
      unused: false,
    })
  })

  it('writes only what differs from the defaults, keeping other parameters', () => {
    expect(
      queryForView({ tab: 'x', type: 'svg' }, { folder: 'brand', filter: null, unused: true }),
    ).toEqual({ tab: 'x', folder: 'brand', unused: '1' })
    expect(queryForView({ folder: 'a' }, { folder: null, filter: null, unused: false })).toEqual({})
  })
})

describe('type filters', () => {
  it('asks for a kind, or for a media type within one', () => {
    expect(filterInput('image')).toEqual({ kinds: ['image'] })
    expect(filterInput('archive')).toEqual({ types: ['application/zip'] })
    expect(filterInput('svg')).toEqual({ types: ['image/svg+xml'] })
  })

  it('tells whether a new upload belongs in the filtered view', () => {
    const png = { kind: 'image' as const, mime: 'image/png' }
    const zip = { kind: 'document' as const, mime: 'application/zip' }

    expect(matchesFilter(png, null)).toBe(true)
    expect(matchesFilter(png, 'image')).toBe(true)
    expect(matchesFilter(png, 'svg')).toBe(false)
    expect(matchesFilter(zip, 'document')).toBe(true)
    expect(matchesFilter(zip, 'archive')).toBe(true)
    expect(matchesFilter(png, 'archive')).toBe(false)
  })
})

describe('the folder tree', () => {
  it('finds children, ancestors, descendants, and heights', () => {
    expect(childrenOf(folders, null).map((item) => item.id)).toEqual(['brand', 'photos'])
    expect(ancestry(folders, 'dark').map((item) => item.name)).toEqual(['Brand', 'Logos', 'Dark'])
    expect(ancestry(folders, null)).toEqual([])
    expect(ancestry(folders, 'gone')).toEqual([])
    expect([...descendantIds(folders, 'brand')].sort()).toEqual(['dark', 'icons', 'logos'])
    expect(folderHeight(folders, 'brand')).toBe(3)
    expect(folderHeight(folders, 'photos')).toBe(1)
  })

  it('creates folders up to three levels deep', () => {
    expect(canCreateIn(folders, null)).toBe(true)
    expect(canCreateIn(folders, 'logos')).toBe(true)
    expect(canCreateIn(folders, 'dark')).toBe(false)
    expect(canCreateIn(folders, 'gone')).toBe(false)
  })

  it('moves a folder only where it fits, never inside itself or where it is', () => {
    expect(canMoveFolder(folders, 'logos', 'photos')).toBe(true)
    expect(canMoveFolder(folders, 'logos', null)).toBe(true)
    expect(canMoveFolder(folders, 'logos', 'brand')).toBe(false)
    expect(canMoveFolder(folders, 'brand', 'dark')).toBe(false)
    expect(canMoveFolder(folders, 'brand', 'brand')).toBe(false)
    // Logos holds Dark: inside Icons (level 2) it would reach level 4.
    expect(canMoveFolder(folders, 'logos', 'icons')).toBe(false)
    expect(canMoveFolder(folders, 'photos', 'logos')).toBe(true)
  })

  it('compares sibling names without case or surrounding spaces', () => {
    expect(nameTaken(folders, 'brand', ' logos ')).toBe(true)
    expect(nameTaken(folders, 'brand', 'Logos', 'logos')).toBe(false)
    expect(nameTaken(folders, null, 'Logos')).toBe(false)
  })
})

describe('dragging inside the library', () => {
  it('drags the whole selection when the dragged asset is in it', () => {
    expect(draggedAssets('a', ['b', 'a'])).toEqual(['b', 'a'])
    expect(draggedAssets('c', ['b', 'a'])).toEqual(['c'])
  })

  it('drops assets into any folder and folders only where they fit', () => {
    expect(canDropInto(folders, { assets: ['a'] }, 'dark')).toBe(true)
    expect(canDropInto(folders, { folder: 'brand' }, 'photos')).toBe(false)
    expect(canDropInto(folders, { folder: 'photos' }, 'brand')).toBe(true)
    expect(canDropInto(folders, null, 'brand')).toBe(false)
  })
})
