<script setup lang="ts">
import {
  FolderInput,
  FolderPlus,
  Images,
  LayoutGrid,
  List,
  SearchX,
  Trash2,
  Upload,
  X,
} from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import AssetDrawer from '../components/AssetDrawer.vue'
import FolderBreadcrumb from '../components/FolderBreadcrumb.vue'
import FolderNameDialog from '../components/FolderNameDialog.vue'
import FolderPickerDialog from '../components/FolderPickerDialog.vue'
import FolderTiles, { type FolderAction } from '../components/FolderTiles.vue'
import MediaGrid from '../components/MediaGrid.vue'
import MediaList from '../components/MediaList.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import SearchBox from '../components/SearchBox.vue'
import UploadQueue from '../components/UploadQueue.vue'
import { runPerRecord } from '../content/bulkActions'
import { formatBytes } from '../media/assets'
import {
  ancestry,
  canCreateIn,
  canDropInto,
  canMoveFolder,
  childrenOf,
  DRAG_TYPE,
  draggedAssets,
  matchesFilter,
  MEDIA_FILTERS,
  queryForView,
  viewFromQuery,
  type LibraryDrag,
  type LibraryView,
  type MediaFilter,
} from '../media/folders'
import { ASSET_KINDS, type Asset, type AssetFolder } from '../media/types'
import {
  ASSET_SORTS,
  columnSortOf,
  DEFAULT_ASSET_SORT,
  GRID_SORTS,
  nextAssetSort,
  SORT_LABELS,
} from '../media/assetSort'
import { useAssetList } from '../media/useAssetList'
import { useAssetFolders } from '../media/useAssetFolders'
import { useUploads } from '../media/useUploads'
import { MEDIA_KEY } from '../menu/menu'
import { useProject } from '../project/useProject'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useStoredChoice } from '../useStoredChoice'
import { useStoredFlag } from '../useStoredFlag'

/**
 * The media library: the folders inside the one open, as tiles under a
 * breadcrumb, then its assets as a grid, read page by page as the grid
 * scrolls (with Load more as well), ordered by date or name, filtered by
 * type and by whether anything uses them. The folder and the filters live
 * in the address (`?folder=…&type=svg&unused=1`). A search covers the
 * whole library unless it is asked to stay in the folder. People who
 * manage media upload into the folder open, with the Upload button or by
 * dropping files anywhere on the screen; create, rename, move, and delete
 * folders; and move files and folders by dragging them onto a folder or a
 * step of the breadcrumb, or with Move to… on a selection, which works by
 * keyboard and on phones; Move to… shows only while there is somewhere
 * else to move them. Delete on a selection deletes the files one by one
 * and keeps those something uses, which stay selected. A tile opens the
 * asset's details in a drawer.
 * The files show as a grid of pictures or, for their type, weight, and alt
 * text at a glance, as a list, which sorts by its column headers where the
 * grid has a menu; each browser keeps the view and the order.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSession()
const project = useProject()
const schema = useSchema()
const toasts = useToasts()
const library = useAssetFolders()

const canUpload = computed(() => session.can('media.manage'))
const view = computed(() => viewFromQuery(route.query))
/** The folder open, once the folders are known to have it; the root otherwise. */
const folder = computed(() =>
  library.folders.value.some((item) => item.id === view.value.folder) ? view.value.folder : null,
)
const trail = computed(() => ancestry(library.folders.value, folder.value))
const folderName = computed(() => trail.value.at(-1)?.name ?? t('panel.media.folders.root'))
const list = useAssetList({
  kinds: () => ASSET_KINDS,
  sort: useStoredChoice('croon.mediaSort', ASSET_SORTS, DEFAULT_ASSET_SORT),
  folder: () => folder.value,
  filter: () => view.value.filter,
  unused: () => view.value.unused,
})
const subfolders = computed(() =>
  list.showsFolder.value ? childrenOf(library.folders.value, folder.value) : [],
)
/**
 * Why no file shows, with what clears it: what the search or a filter found
 * nothing for, or an empty folder or library; nothing when the folder holds
 * folders, which show instead.
 */
const empty = computed(
  (): { title: string; text?: string; clears?: 'search' | 'filters' } | null => {
    const query = list.search.value.trim()

    if (query !== '') return { title: t('panel.media.noMatches', { query }), clears: 'search' }
    if (view.value.unused) return { title: t('panel.media.emptyUnused'), clears: 'filters' }
    if (view.value.filter !== null) return { title: t('panel.media.emptyKinds'), clears: 'filters' }
    if (subfolders.value.length > 0) return null
    if (folder.value !== null) return { title: t('panel.media.folders.empty') }

    return {
      title: t('panel.media.empty'),
      text: canUpload.value ? t('panel.media.emptyText') : undefined,
    }
  },
)
const showSkeleton = useDelayedFlag(computed(() => list.loading.value && !list.loaded.value))
const opened = ref<string | null>(null)
const drawerOpen = computed({
  get: () => opened.value !== null,
  set: (open) => {
    if (!open) opened.value = null
  },
})
const dragging = ref(false)
const fileInput = useTemplateRef('fileInput')
const sentinel = useTemplateRef('sentinel')
const maxUpload = computed(() =>
  project.maxUploadMb.value === null
    ? null
    : formatBytes(project.maxUploadMb.value * 1_048_576, locale.value),
)
/** The grid's orders, with the one chosen in the list when it is another. */
const sortOptions = computed(() =>
  GRID_SORTS.includes(list.sort.value) ? GRID_SORTS : [...GRID_SORTS, list.sort.value],
)
const asList = useStoredFlag('croon.mediaList', false)
const layout = computed({
  get: (): 'grid' | 'list' => (asList.value ? 'list' : 'grid'),
  set: (value: 'grid' | 'list' | null) => {
    asList.value = value === 'list'
  },
})
const layoutOptions = computed(() => [
  {
    value: 'grid' as const,
    label: t('panel.media.layouts.grid'),
    title: t('panel.media.layouts.grid'),
  },
  {
    value: 'list' as const,
    label: t('panel.media.layouts.list'),
    title: t('panel.media.layouts.list'),
  },
])
const primaryLocale = computed(() => schema.localeCodes.value[0] ?? 'en')

/** Assets ticked to move together, in the order they were ticked. */
const selected = ref<string[]>([])
/** What is being dragged inside the library, if anything. */
const drag = ref<LibraryDrag | null>(null)

const uploads = useUploads({
  maxBytes: project.maxUploadBytes,
  maxImagePixels: project.maxImagePixels,
  folder: () => folder.value,
  added: (asset: Asset) => {
    // Shown only where it belongs: the folder open, the type filter, and no
    // search, which only the server can match. A new file is unused, so that filter keeps it.
    if (
      list.showsFolder.value &&
      list.search.value.trim() === '' &&
      asset.folder === folder.value &&
      matchesFilter(asset, view.value.filter)
    ) {
      list.upsert(asset)
    }
    toasts.show(t('panel.toasts.assetUploaded', { name: asset.name }))
  },
})

/** Changes the folder or a filter; opening a folder adds a history entry, so Back returns. */
function setView(changes: Partial<LibraryView>, push = false): void {
  const query = queryForView(route.query, { ...view.value, ...changes })

  void (push ? router.push({ query }) : router.replace({ query }))
}

const filterModel = computed({
  get: () => view.value.filter ?? 'all',
  set: (value: MediaFilter | 'all') => setView({ filter: value === 'all' ? null : value }),
})
const unusedModel = computed({
  get: () => view.value.unused,
  set: (unused: boolean) => setView({ unused }),
})

/** Shows every file of the folder again. */
function clearSearch(): void {
  list.search.value = ''
}

/** Shows every kind of file again, used or not. */
function clearFilters(): void {
  setView({ filter: null, unused: false })
}

function openFolder(id: string | null): void {
  if (id !== folder.value) setView({ folder: id }, true)
}

watch(folder, () => {
  selected.value = []
})

function choose(event: Event): void {
  const input = event.target as HTMLInputElement
  const files = Array.from(input.files ?? [])

  input.value = ''
  void uploads.add(files)
}

/** Dragging files over the screen shows where to drop them; the library's own drags pass. */
function hasFiles(event: DragEvent): boolean {
  const types = event.dataTransfer?.types ?? []

  return canUpload.value && types.includes('Files') && !types.includes(DRAG_TYPE)
}

function dragOver(event: DragEvent): void {
  if (!hasFiles(event)) return

  event.preventDefault()
  dragging.value = true
}

function dragLeave(event: DragEvent): void {
  if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) {
    dragging.value = false
  }
}

function drop(event: DragEvent): void {
  if (!hasFiles(event)) return

  event.preventDefault()
  dragging.value = false
  void uploads.add(Array.from(event.dataTransfer?.files ?? []))
}

function toggle(asset: Asset, checked: boolean): void {
  selected.value = checked
    ? [...selected.value.filter((id) => id !== asset.id), asset.id]
    : selected.value.filter((id) => id !== asset.id)
}

function startDrag(event: DragEvent, payload: LibraryDrag): void {
  if (!canUpload.value || !event.dataTransfer) return

  drag.value = payload
  event.dataTransfer.effectAllowed = 'move'
  event.dataTransfer.setData(DRAG_TYPE, JSON.stringify(payload))
}

function dragAsset(asset: Asset, event: DragEvent): void {
  startDrag(event, { assets: draggedAssets(asset.id, selected.value) })
}

function dragFolder(item: AssetFolder, event: DragEvent): void {
  startDrag(event, { folder: item.id })
}

function canDrop(target: string | null): boolean {
  if (drag.value !== null && 'assets' in drag.value && list.showsFolder.value) {
    return target !== folder.value && canDropInto(library.folders.value, drag.value, target)
  }

  return canDropInto(library.folders.value, drag.value, target)
}

function dropInto(target: string | null): void {
  const payload = drag.value

  drag.value = null
  if (payload === null) return
  if ('folder' in payload) void moveFolder(payload.folder, target)
  else void moveAssets(payload.assets, target)
}

function targetName(target: string | null): string {
  return (
    library.folders.value.find((item) => item.id === target)?.name ?? t('panel.media.folders.root')
  )
}

async function moveAssets(ids: readonly string[], target: string | null): Promise<boolean> {
  try {
    const filed = await library.moveAssets(ids, target)

    toasts.show(t('panel.toasts.assetsMoved', { folder: targetName(filed) }, ids.length))
    selected.value = selected.value.filter((id) => !ids.includes(id))
    void list.load()

    return true
  } catch {
    toasts.show(t('panel.toasts.assetsMoveFailed'), 'error')

    return false
  }
}

/**
 * Whether the selection has somewhere to go: a folder, or the root, that
 * some selected file is not in already. Without folders, every file is in
 * the root, so there is nowhere.
 */
const canMoveSelection = computed(() => {
  const ticked = new Set(selected.value)
  const from = list.assets.value
    .filter((asset) => ticked.has(asset.id))
    .map((asset) => asset.folder)

  return [null, ...library.folders.value.map((item) => item.id)].some((target) =>
    from.some((current) => current !== target),
  )
})

/** Deleting the selection: whether it is being confirmed, and how far it has got. */
const confirmingDelete = ref(false)
const deleteProgress = ref<{ done: number; total: number } | null>(null)

/**
 * Deletes the selected files one after another, so each fits the server's
 * time limits. The server keeps those a record or a setting uses, which
 * stay selected; the toast says how many.
 */
async function deleteSelection(): Promise<void> {
  const ids = [...selected.value]
  const { done, invalid, skipped, failed } = await runPerRecord(
    ids,
    // A file deleted meanwhile, such as from another tab, is gone as asked.
    (id) =>
      operation('assets.delete', { id }).catch((error: unknown) => {
        if (!(error instanceof ApiError && error.status === 404)) throw error
      }),
    (handled, total) => {
      deleteProgress.value = { done: handled, total }
    },
  )
  const kept = invalid.length + skipped.length

  deleteProgress.value = null
  confirmingDelete.value = false
  done.forEach((id) => list.forget(id))
  selected.value = selected.value.filter((id) => !done.includes(id))
  if (done.length > 0) void library.load()

  const parts = [t('panel.toasts.assetsDeleted', { n: done.length }, done.length)]

  if (kept > 0) parts.push(t('panel.toasts.assetsKept', { n: kept }, kept))

  toasts.show(
    failed
      ? t('panel.toasts.assetsDeleteStopped', { n: done.length }, done.length)
      : parts.join(', '),
    done.length === 0 ? 'error' : failed || kept > 0 ? 'warning' : 'success',
  )
}

/** The dialog that moves the selection or a folder, and what it moves. */
const moving = ref<{ assets: string[] } | { folder: AssetFolder } | null>(null)
const moveOpen = computed({
  get: () => moving.value !== null,
  set: (open) => {
    if (!open) moving.value = null
  },
})
const moveBusy = ref(false)
const moveError = ref<string | undefined>()
const moveTitle = computed(() =>
  moving.value === null
    ? ''
    : 'folder' in moving.value
      ? t('panel.media.folders.moveFolderTitle', { name: moving.value.folder.name })
      : t('panel.media.folders.moveAssetsTitle', moving.value.assets.length),
)

function moveAllowed(target: string | null): boolean {
  if (moving.value === null) return false
  if ('folder' in moving.value)
    return canMoveFolder(library.folders.value, moving.value.folder.id, target)

  return !list.showsFolder.value || target !== folder.value
}

function startMove(payload: { assets: string[] } | { folder: AssetFolder }): void {
  moveError.value = undefined
  moving.value = payload
}

async function confirmMove(target: string | null): Promise<void> {
  const payload = moving.value

  if (payload === null) return

  moveBusy.value = true
  moveError.value = undefined

  try {
    const done =
      'folder' in payload
        ? await moveFolder(payload.folder.id, target, true)
        : await moveAssets(payload.assets, target)

    if (done) moving.value = null
  } finally {
    moveBusy.value = false
  }
}

function folderError(error: unknown): string {
  const code = error instanceof ApiError ? (error.errors.parentId ?? error.errors.name) : undefined

  return code && ['taken', 'too_deep', 'inside_itself'].includes(code)
    ? t(`panel.media.folders.errors.${code}`)
    : t('panel.errors.unexpected')
}

async function moveFolder(id: string, target: string | null, inDialog = false): Promise<boolean> {
  try {
    const moved = await library.move(id, target)

    toasts.show(t('panel.toasts.folderMoved', { name: moved.name, folder: targetName(target) }))

    return true
  } catch (error) {
    if (inDialog) moveError.value = folderError(error)
    else toasts.show(folderError(error), 'error')

    return false
  }
}

/** The dialog that names a new folder or renames one. */
const naming = ref<{ folder: AssetFolder | null } | null>(null)
const nameOpen = computed({
  get: () => naming.value !== null,
  set: (open) => {
    if (!open) naming.value = null
  },
})
const nameBusy = ref(false)
const nameError = ref<string | undefined>()

function startNaming(item: AssetFolder | null): void {
  nameError.value = undefined
  naming.value = { folder: item }
}

async function saveName(name: string): Promise<void> {
  const renamed = naming.value?.folder ?? null

  nameBusy.value = true
  nameError.value = undefined

  try {
    if (renamed) {
      await library.rename(renamed.id, name)
      toasts.show(t('panel.toasts.folderRenamed'))
    } else {
      await library.create(name, folder.value)
      toasts.show(t('panel.toasts.folderCreated', { name: name.trim() }))
    }

    naming.value = null
  } catch (error) {
    const code =
      error instanceof ApiError ? (error.errors.name ?? error.errors.parentId) : undefined

    nameError.value =
      code && ['taken', 'too_deep', 'invalid', 'too_long', 'required'].includes(code)
        ? t(`panel.media.folders.errors.${code}`)
        : t('panel.errors.unexpected')
  } finally {
    nameBusy.value = false
  }
}

/** The folder whose deletion is being confirmed. */
const deleting = ref<AssetFolder | null>(null)
const deleteOpen = computed({
  get: () => deleting.value !== null,
  set: (open) => {
    if (!open) deleting.value = null
  },
})
const deleteBusy = ref(false)
const deleteError = ref<string | undefined>()

async function confirmDelete(): Promise<void> {
  const target = deleting.value

  if (target === null) return

  deleteBusy.value = true
  deleteError.value = undefined

  try {
    await library.remove(target.id)
    toasts.show(
      t('panel.toasts.folderDeleted', { name: target.name, folder: targetName(target.parentId) }),
    )
    deleting.value = null
    void list.load()
  } catch {
    deleteError.value = t('panel.errors.unexpected')
  } finally {
    deleteBusy.value = false
  }
}

function folderAction(item: AssetFolder, action: FolderAction): void {
  if (action === 'rename') startNaming(item)
  else if (action === 'move') startMove({ folder: item })
  else {
    deleteError.value = undefined
    deleting.value = item
  }
}

/** The next page loads when the end of the grid comes into view. */
let observer: IntersectionObserver | undefined

onMounted(async () => {
  void project.maxUploadBytes()
  observer = new IntersectionObserver((entries) => {
    if (entries.some((entry) => entry.isIntersecting) && list.more.value && !list.loading.value) {
      void list.load(true)
    }
  })
  await start()
})

/**
 * Reads the folders, then the assets of the one open. When the folders
 * cannot be read, the library says so with Retry and keeps the address,
 * so retrying opens the same folder.
 */
async function start(): Promise<void> {
  await library.load()

  if (library.failed.value) return

  // A folder deleted since the address was shared opens the root.
  if (view.value.folder !== null && folder.value === null) setView({ folder: null })
  // Opening a folder reloads the list on its own.
  if (folder.value === null) void list.load()
}

function retry(): void {
  void (library.failed.value ? start() : list.load())
}

watch(sentinel, (element, previous) => {
  if (previous) observer?.unobserve(previous)
  if (element) observer?.observe(element)
})

onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <PageColumn class="media" @dragover="dragOver" @dragleave="dragLeave" @drop="drop">
    <PageHeader
      :title="schema.menuLabel(MEDIA_KEY, t('panel.media.title'))"
      :description="t('panel.media.description')"
      docs="media"
    >
      <template v-if="canUpload" #actions>
        <AppButton
          v-if="canCreateIn(library.folders.value, folder)"
          variant="secondary"
          :disabled="!library.loaded.value"
          @click="startNaming(null)"
        >
          <AppIcon :icon="FolderPlus" />
          {{ t('panel.media.folders.new') }}
        </AppButton>
        <AppTooltip v-else v-slot="{ id }" :text="t('panel.media.folders.errors.too_deep')">
          <AppButton variant="secondary" aria-disabled="true" :aria-describedby="id">
            <AppIcon :icon="FolderPlus" />
            {{ t('panel.media.folders.new') }}
          </AppButton>
        </AppTooltip>
        <AppButton @click="fileInput?.click()">
          <AppIcon :icon="Upload" />
          {{ t('panel.media.upload') }}
        </AppButton>
        <input
          ref="fileInput"
          class="visually-hidden"
          type="file"
          multiple
          tabindex="-1"
          aria-hidden="true"
          @change="choose"
        />
      </template>
    </PageHeader>

    <div class="media__body">
      <!-- At the root it would only repeat the page's title; in a folder, it leads back. -->
      <FolderBreadcrumb
        v-if="trail.length > 0"
        :trail="trail"
        :can-drop="canDrop"
        @open="openFolder"
        @drop="dropInto"
      />

      <div class="media__toolbar">
        <SearchBox
          v-model="list.search.value"
          class="media__search"
          :label="t('panel.media.search')"
          aria-controls="media-results"
        />
        <label class="media__select">
          <span class="visually-hidden">{{ t('panel.media.type') }}</span>
          <select v-model="filterModel">
            <option value="all">{{ t('panel.media.types.all') }}</option>
            <option v-for="filter in MEDIA_FILTERS" :key="filter" :value="filter">
              {{ t(`panel.media.types.${filter}`) }}
            </option>
          </select>
        </label>
        <!-- The list sorts by its column headers instead. -->
        <label v-if="layout === 'grid'" class="media__select">
          <span class="visually-hidden">{{ t('panel.media.sort') }}</span>
          <select v-model="list.sort.value">
            <option v-for="sort in sortOptions" :key="sort" :value="sort">
              {{ t(`panel.media.sorts.${SORT_LABELS[sort]}`) }}
            </option>
          </select>
        </label>
        <label class="media__switch">
          <AppSwitch v-model="unusedModel" />
          {{ t('panel.media.unusedFilter') }}
        </label>
        <SegmentedControl
          v-model="layout"
          class="media__layout"
          name="media-layout"
          :label="t('panel.media.layout')"
          :options="layoutOptions"
        >
          <template #option="{ option }">
            <AppIcon :icon="option.value === 'grid' ? LayoutGrid : List" />
            <span class="visually-hidden">{{ option.label }}</span>
          </template>
        </SegmentedControl>
      </div>

      <p v-if="folder !== null && list.search.value.trim() !== ''" class="media__scope">
        <label class="media__switch">
          <input v-model="list.searchInFolder.value" type="checkbox" />
          {{ t('panel.media.folders.searchInFolder', { name: folderName }) }}
        </label>
      </p>

      <p v-if="canUpload" class="media__hint">
        {{
          maxUpload
            ? t('panel.media.dropHint', { size: maxUpload })
            : t('panel.media.dropHintPlain')
        }}
      </p>

      <UploadQueue
        :items="uploads.items.value"
        @retry="uploads.retry"
        @remove="uploads.remove"
        @use-existing="uploads.useExisting"
        @keep-both="uploads.keepBoth"
      />

      <FolderTiles
        v-if="subfolders.length > 0"
        :folders="subfolders"
        :manage="canUpload"
        :can-drop="canDrop"
        @open="(item) => openFolder(item.id)"
        @action="folderAction"
        @drag="dragFolder"
        @drag-end="drag = null"
        @drop="dropInto"
      />

      <div
        v-if="selected.length > 0"
        class="media__selection"
        role="region"
        :aria-label="t('panel.media.selection')"
      >
        <span class="media__selection-count">
          {{
            deleteProgress
              ? t('panel.records.bulk.progress', deleteProgress)
              : t('panel.media.selected', selected.length)
          }}
        </span>
        <AppButton
          v-if="canMoveSelection"
          variant="secondary"
          :disabled="deleteProgress !== null"
          @click="startMove({ assets: [...selected] })"
        >
          <AppIcon :icon="FolderInput" />
          {{ t('panel.media.folders.moveTo') }}
        </AppButton>
        <AppButton
          variant="secondary"
          :disabled="deleteProgress !== null"
          @click="confirmingDelete = true"
        >
          <AppIcon :icon="Trash2" />
          {{ t('panel.media.deleteSelection') }}
        </AppButton>
        <AppTooltip :text="t('panel.media.clearSelection')">
          <AppButton
            variant="ghost"
            size="icon"
            :disabled="deleteProgress !== null"
            :aria-label="t('panel.media.clearSelection')"
            @click="selected = []"
          >
            <AppIcon :icon="X" />
          </AppButton>
        </AppTooltip>
      </div>

      <div id="media-results" class="media__results" :aria-busy="list.loading.value">
        <p v-if="library.failed.value || list.failed.value" class="media__empty" role="alert">
          {{ t('panel.media.loadFailed') }}
          <AppButton variant="ghost" @click="retry">{{ t('panel.relations.retry') }}</AppButton>
        </p>
        <MediaList
          v-else-if="layout === 'list' && (showSkeleton || list.assets.value.length > 0)"
          v-model:selected="selected"
          :sort="columnSortOf(list.sort.value)"
          :assets="list.assets.value"
          :primary-locale="primaryLocale"
          :manage="canUpload"
          :loading="showSkeleton"
          :folder-name="list.showsFolder.value ? undefined : targetName"
          @update:sort="(sort) => (list.sort.value = nextAssetSort(list.sort.value, sort))"
          @open="(asset) => (opened = asset.id)"
          @drag="dragAsset"
          @drag-end="drag = null"
        />
        <div v-else-if="showSkeleton" class="media__skeletons">
          <AppSkeleton v-for="index in 12" :key="index" height="10rem" />
        </div>
        <MediaGrid
          v-else-if="list.assets.value.length > 0"
          :assets="list.assets.value"
          :mode="canUpload ? 'manage' : 'open'"
          :selected="selected"
          @open="(asset) => (opened = asset.id)"
          @toggle="toggle"
          @drag="dragAsset"
          @drag-end="drag = null"
        />
        <EmptyState
          v-else-if="list.loaded.value && !list.loading.value && empty !== null"
          :icon="empty.clears ? SearchX : Images"
          :title="empty.title"
          :text="empty.text"
        >
          <template v-if="empty.clears" #action>
            <AppButton v-if="empty.clears === 'search'" variant="secondary" @click="clearSearch">
              {{ t('panel.common.clearSearch') }}
            </AppButton>
            <AppButton v-else variant="secondary" @click="clearFilters">
              {{ t('panel.common.clearFilters') }}
            </AppButton>
          </template>
        </EmptyState>
        <div ref="sentinel" class="media__sentinel" />
        <AppButton
          v-if="list.more.value"
          class="media__more"
          variant="ghost"
          :busy="list.loading.value"
          @click="list.load(true)"
        >
          {{ t('panel.relations.loadMore', { n: list.total.value - list.assets.value.length }) }}
        </AppButton>
      </div>
      <p class="visually-hidden" role="status">
        {{ list.loading.value ? '' : t('panel.media.found', list.total.value) }}
      </p>
    </div>

    <div v-if="dragging" class="media__drop" aria-hidden="true">
      <AppIcon :icon="Upload" :size="28" />
      {{ t('panel.media.drop') }}
    </div>

    <AssetDrawer
      v-if="opened"
      :key="opened"
      v-model:open="drawerOpen"
      :asset-id="opened"
      @updated="list.upsert"
      @deleted="list.forget"
    />

    <FolderNameDialog
      v-model:open="nameOpen"
      :title="
        naming?.folder
          ? t('panel.media.folders.renameTitle', { name: naming.folder.name })
          : t('panel.media.folders.newTitle', { name: folderName })
      "
      :action="naming?.folder ? t('panel.media.folders.rename') : t('panel.media.folders.create')"
      :initial="naming?.folder?.name ?? ''"
      :busy="nameBusy"
      :error="nameError"
      @save="saveName"
    />

    <FolderPickerDialog
      v-model:open="moveOpen"
      :title="moveTitle"
      :folders="library.folders.value"
      :allowed="moveAllowed"
      :busy="moveBusy"
      :error="moveError"
      @choose="confirmMove"
    />

    <ConfirmDialog
      v-model:open="confirmingDelete"
      :title="t('panel.media.deleteSelectionTitle', selected.length)"
      :action="t('panel.media.deleteSelectionAction', selected.length)"
      :busy="deleteProgress !== null"
      @confirm="deleteSelection"
    >
      <p>{{ t('panel.media.deleteSelectionText', selected.length) }}</p>
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t('panel.media.folders.deleteTitle', { name: deleting?.name ?? '' })"
      :action="t('panel.media.folders.deleteAction')"
      :busy="deleteBusy"
      :error="deleteError"
      @confirm="confirmDelete"
    >
      <p>
        {{
          t('panel.media.folders.deleteText', { folder: targetName(deleting?.parentId ?? null) })
        }}
      </p>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.media {
  position: relative;

  &__body {
    display: grid;
    // One track no wider than the column, so a wide list scrolls inside it.
    grid-template-columns: minmax(0, 1fr);
    gap: var(--space-m);
    padding-bottom: var(--space-xl);
  }

  &__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  &__search {
    flex: 1 1 16rem;
  }

  // Last in the toolbar, whatever wraps before it.
  &__layout {
    margin-left: auto;
  }

  &__select {
    // On a phone the type and the order share a row, half each.
    @container page (width < 40rem) {
      flex: 1 1 calc(50% - var(--space-xs));
      min-width: 0;
    }
  }

  &__select select {
    @include text-control;
    @include select-chevron;

    width: auto;

    @container page (width < 40rem) {
      width: 100%;
    }
  }

  &__switch {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
    cursor: pointer;
  }

  &__scope {
    margin: calc(var(--space-xs) * -1) 0 0;
  }

  &__selection {
    position: sticky;
    top: var(--space-xs);
    z-index: 4;
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
    padding: var(--space-xs) var(--space-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-l);
    box-shadow: var(--shadow);
  }

  &__selection-count {
    margin-right: auto;
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__hint {
    margin: calc(var(--space-xs) * -1) 0 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__results {
    display: grid;
    gap: var(--space-m);
  }

  &__skeletons {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr));
    gap: var(--space-s);
  }

  &__empty {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__sentinel {
    height: 1px;
  }

  &__more {
    justify-self: center;
  }

  &__drop {
    position: absolute;
    inset: 0;
    z-index: 5;
    display: grid;
    gap: var(--space-xs);
    place-content: center;
    justify-items: center;
    font-weight: 500;
    color: var(--color-accent-text);
    background: color-mix(in srgb, var(--color-accent) 8%, var(--color-surface-raised) 80%);
    border: 2px dashed var(--color-accent);
    border-radius: var(--radius-xl);
    pointer-events: none;
  }
}
</style>
