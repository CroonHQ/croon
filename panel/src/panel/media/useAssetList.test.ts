import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { listInput, useAssetList, type AssetListState } from './useAssetList'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation,
}))

describe('useAssetList', () => {
  afterEach(() => operation.mockReset())

  it('asks the server to leave out the media types a field refuses, so counts stay true', async () => {
    operation.mockResolvedValue({ assets: [], total: 0 })
    const list = useAssetList({ kinds: () => ['image'], excludeTypes: () => ['image/svg+xml'] })

    await list.load()

    expect(operation).toHaveBeenCalledWith('assets.list', {
      kinds: ['image'],
      sort: '-createdAt',
      limit: 40,
      offset: 0,
      excludeTypes: ['image/svg+xml'],
    })
  })

  it('sends no exclusion when there is none', async () => {
    operation.mockResolvedValue({ assets: [], total: 0 })

    await useAssetList({ kinds: () => ['image', 'document'] }).load()

    expect(operation.mock.calls[0]?.[1]).not.toHaveProperty('excludeTypes')
  })

  it('reloads when the folder or a filter changes, and asks for them', async () => {
    operation.mockResolvedValue({ assets: [], total: 0 })
    const folder = ref<string | null>('f1')
    const list = useAssetList({
      kinds: () => ['image', 'document'],
      folder: () => folder.value,
      filter: () => 'archive',
      unused: () => true,
    })

    await list.load()
    folder.value = null
    await nextTick()

    expect(operation.mock.calls[0]?.[1]).toMatchObject({
      folder: 'f1',
      unused: true,
      types: ['application/zip'],
    })
    expect(operation.mock.calls[1]?.[1]).toMatchObject({ folder: null })
  })
})

describe('listInput', () => {
  const state: AssetListState = {
    kinds: ['image', 'document'],
    kind: 'all',
    sort: '-createdAt',
    search: '',
    limit: 40,
    offset: 0,
    excludeTypes: [],
    extensions: [],
    folder: 'f1',
    searchInFolder: false,
    filter: null,
    unused: false,
  }

  it('lists the open folder, the root as null', () => {
    expect(listInput(state)).toEqual({
      kinds: ['image', 'document'],
      sort: '-createdAt',
      limit: 40,
      offset: 0,
      folder: 'f1',
    })
    expect(listInput({ ...state, folder: null })).toMatchObject({ folder: null })
    expect(listInput({ ...state, folder: undefined })).not.toHaveProperty('folder')
  })

  it('searches the whole library unless asked to stay in the folder', () => {
    expect(listInput({ ...state, search: ' dune ' })).toEqual({
      kinds: ['image', 'document'],
      sort: '-createdAt',
      limit: 40,
      offset: 0,
      search: 'dune',
    })
    expect(listInput({ ...state, search: 'dune', searchInFolder: true })).toMatchObject({
      folder: 'f1',
      search: 'dune',
    })
    // The root is the whole library: there is no folder to stay in.
    expect(
      listInput({ ...state, folder: null, search: 'dune', searchInFolder: true }),
    ).not.toHaveProperty('folder')
  })

  it('narrows to a type filter instead of the kinds offered', () => {
    expect(listInput({ ...state, filter: 'svg' })).toMatchObject({
      kinds: ['image', 'document'],
      types: ['image/svg+xml'],
    })
    expect(listInput({ ...state, filter: 'video' })).toMatchObject({ kinds: ['video'] })
    expect(listInput({ ...state, extensions: ['vtt'] })).toMatchObject({ extensions: ['vtt'] })
    expect(listInput({ ...state, unused: true })).toMatchObject({ unused: true })
  })
})
