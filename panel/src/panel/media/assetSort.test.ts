import { describe, expect, it } from 'vitest'
import {
  ASSET_SORTS,
  assetSortOf,
  columnSortOf,
  DEFAULT_ASSET_SORT,
  nextAssetSort,
} from './assetSort'

describe('asset sorts', () => {
  it('turn into column sorts and back, the default on Uploaded', () => {
    expect(columnSortOf(DEFAULT_ASSET_SORT)).toEqual({ key: 'createdAt', descending: true })
    expect(columnSortOf('-size')).toEqual({ key: 'size', descending: true })
    expect(columnSortOf('name')).toEqual({ key: 'name', descending: false })

    for (const sort of ASSET_SORTS) {
      expect(assetSortOf(columnSortOf(sort))).toBe(sort)
    }
  })

  it('change on every header click, Uploaded between newest and oldest first', () => {
    expect(nextAssetSort('-size', null)).toBe(DEFAULT_ASSET_SORT)
    expect(nextAssetSort(DEFAULT_ASSET_SORT, null)).toBe('createdAt')
    expect(nextAssetSort('createdAt', { key: 'createdAt', descending: true })).toBe('-createdAt')
    expect(nextAssetSort(DEFAULT_ASSET_SORT, { key: 'name', descending: false })).toBe('name')
  })

  it('fall back on the default for no column or one that does not sort', () => {
    expect(assetSortOf(null)).toBe(DEFAULT_ASSET_SORT)
    expect(assetSortOf({ key: 'dimensions', descending: false })).toBe(DEFAULT_ASSET_SORT)
  })
})
