import { computed, ref, watch, type Ref } from 'vue'
import { operation } from '../../shared/api'
import { DEFAULT_ASSET_SORT, type AssetSort } from './assetSort'
import { filterInput, type MediaFilter } from './folders'
import type { Asset, AssetKind } from './types'

/** How long typing pauses before searching, in milliseconds. */
const SEARCH_DELAY = 250

/** Everything that decides which assets a list asks for. */
export interface AssetListState {
  /** The kinds offered; `kind` picks one of them, or `all`. */
  kinds: readonly AssetKind[]
  kind: AssetKind | 'all'
  sort: AssetSort
  search: string
  limit: number
  offset: number
  excludeTypes: readonly string[]
  /** The only extensions offered; any when empty. */
  extensions: readonly string[]
  /** The folder open (null for the root), or undefined where folders are not browsed. */
  folder: string | null | undefined
  /** Whether a search stays in the open folder rather than covering the whole library. */
  searchInFolder: boolean
  filter: MediaFilter | null
  unused: boolean
}

/**
 * Whether a list shows the open folder's assets: always while not
 * searching, and while searching only when asked to stay in it; otherwise
 * a search covers the whole library, as it always does from its root.
 */
export function inFolder(
  state: Pick<AssetListState, 'folder' | 'search' | 'searchInFolder'>,
): boolean {
  if (state.folder === undefined) return false

  return state.search.trim() === '' || (state.searchInFolder && state.folder !== null)
}

/** The `assets.list` input of a list's state. */
export function listInput(state: AssetListState): Record<string, unknown> {
  const filtered = state.filter === null ? {} : filterInput(state.filter)
  const search = state.search.trim()

  return {
    kinds: filtered.kinds ?? (state.kind === 'all' ? state.kinds : [state.kind]),
    sort: state.sort,
    limit: state.limit,
    offset: state.offset,
    ...(search === '' ? {} : { search }),
    ...(state.excludeTypes.length ? { excludeTypes: state.excludeTypes } : {}),
    ...(state.extensions.length ? { extensions: state.extensions } : {}),
    ...(filtered.types ? { types: filtered.types } : {}),
    ...(inFolder(state) ? { folder: state.folder } : {}),
    ...(state.unused ? { unused: true } : {}),
  }
}

/**
 * A page-by-page view of the media library (`assets.list`) for the library
 * screen and the chooser: search by name or alt text as the person types,
 * a kind to filter by (`all`, or one of `kinds`), and an order, without
 * the media types `excludeTypes` names and, with `extensions`, only files
 * that have one of them, which the server decides so counts stay true. With `folder`, it shows that folder's assets, and a
 * search covers the whole library unless `searchInFolder`; `filter` and
 * `unused` narrow it further. `sort` is the order to keep it in, such as
 * one the browser remembers; newest first otherwise. Only the latest
 * request shows, so slow answers never replace newer ones.
 */
export function useAssetList(options: {
  kinds: () => readonly AssetKind[]
  excludeTypes?: () => readonly string[]
  extensions?: () => readonly string[]
  folder?: () => string | null
  filter?: () => MediaFilter | null
  unused?: () => boolean
  sort?: Ref<AssetSort>
  pageSize?: number
}) {
  const pageSize = options.pageSize ?? 40
  const search = ref('')
  const kind = ref<AssetKind | 'all'>('all')
  const sort = options.sort ?? ref<AssetSort>(DEFAULT_ASSET_SORT)
  const searchInFolder = ref(false)
  const assets = ref<Asset[]>([])
  const total = ref(0)
  const loading = ref(false)
  const failed = ref(false)
  const loaded = ref(false)
  const more = computed(() => !failed.value && assets.value.length < total.value)
  let latest = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  function state(offset: number): AssetListState {
    return {
      kinds: options.kinds(),
      kind: kind.value,
      sort: sort.value,
      search: search.value,
      limit: pageSize,
      offset,
      excludeTypes: options.excludeTypes?.() ?? [],
      extensions: options.extensions?.() ?? [],
      folder: options.folder?.(),
      searchInFolder: searchInFolder.value,
      filter: options.filter?.() ?? null,
      unused: options.unused?.() ?? false,
    }
  }

  /** Whether the assets shown are the open folder's, rather than the whole library's. */
  const showsFolder = computed(() => inFolder(state(0)))

  async function load(next = false): Promise<void> {
    const current = ++latest

    loading.value = true
    failed.value = false

    try {
      const page = await operation<{ assets: Asset[]; total: number }>(
        'assets.list',
        listInput(state(next ? assets.value.length : 0)),
      )

      if (current !== latest) return

      assets.value = next ? [...assets.value, ...page.assets] : page.assets
      total.value = page.total
      loaded.value = true
    } catch {
      if (current === latest) failed.value = true
    } finally {
      if (current === latest) loading.value = false
    }
  }

  watch(
    [kind, sort, () => options.folder?.(), () => options.filter?.(), () => options.unused?.()],
    () => void load(),
  )
  // Staying in the folder only changes what a search covers.
  watch(searchInFolder, () => {
    if (search.value.trim() !== '') void load()
  })
  watch(search, () => {
    clearTimeout(timer)
    timer = setTimeout(() => void load(), SEARCH_DELAY)
  })

  /** Shows an asset added elsewhere first, or one changed elsewhere in place. */
  function upsert(asset: Asset): void {
    const index = assets.value.findIndex((item) => item.id === asset.id)

    if (index >= 0) {
      assets.value = assets.value.map((item) => (item.id === asset.id ? asset : item))
    } else {
      assets.value = [asset, ...assets.value]
      total.value++
    }
  }

  function forget(id: string): void {
    const before = assets.value.length

    assets.value = assets.value.filter((item) => item.id !== id)
    total.value -= before - assets.value.length
  }

  return {
    search,
    kind,
    sort,
    searchInFolder,
    showsFolder,
    assets,
    total,
    loading,
    failed,
    loaded,
    more,
    load,
    upsert,
    forget,
  }
}
