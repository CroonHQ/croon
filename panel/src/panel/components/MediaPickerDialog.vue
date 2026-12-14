<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { ancestry, childrenOf } from '../media/folders'
import type { Asset, AssetKind } from '../media/types'
import { useAssetFolders } from '../media/useAssetFolders'
import { useAssetList } from '../media/useAssetList'
import FolderBreadcrumb from './FolderBreadcrumb.vue'
import FolderTiles from './FolderTiles.vue'
import MediaGrid from './MediaGrid.vue'
import SearchBox from './SearchBox.vue'

/**
 * Chooses assets from the library: the same grid as the Media screen, only
 * of the accepted kinds (a switch between them when there are several),
 * searched by name or alt text as the person types, 40 at a time with Load
 * more. Assets in `exclude` (those already chosen) are marked and left
 * alone, and those of a refused media type or extension are not offered.
 * With `multiple`, assets are ticked and added together; otherwise
 * choosing one adds it at once.
 */
const props = defineProps<{
  kinds: readonly AssetKind[]
  exclude: readonly string[]
  /** Refused media types: their assets are not offered. */
  refusedTypes?: readonly string[]
  /** The only extensions accepted; any when left out or empty. */
  extensions?: readonly string[]
  multiple: boolean
  /** The name of what the assets are chosen for, in the title. */
  label: string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ pick: [assets: Asset[]] }>()
const { t } = useI18n()

const library = useAssetFolders()
/** The folder browsed, null for the root. */
const folder = ref<string | null>(null)
const list = useAssetList({
  kinds: () => props.kinds,
  excludeTypes: () => props.refusedTypes ?? [],
  extensions: () => props.extensions ?? [],
  folder: () => folder.value,
})
const trail = computed(() => ancestry(library.folders.value, folder.value))
const subfolders = computed(() =>
  list.showsFolder.value ? childrenOf(library.folders.value, folder.value) : [],
)
/** Ticked assets, in the order they were ticked. */
const chosen = ref<Asset[]>([])
const kindOptions = computed(() => [
  { value: 'all' as const, label: t('panel.media.kinds.all') },
  ...props.kinds.map((kind) => ({ value: kind, label: t(`panel.media.kinds.${kind}`) })),
])

watch(open, async (isOpen) => {
  if (!isOpen) return

  chosen.value = []
  list.search.value = ''
  list.kind.value = 'all'
  list.searchInFolder.value = false
  folder.value = null
  void list.load()
  await library.load()
})

function toggle(asset: Asset, checked: boolean): void {
  if (!props.multiple) {
    pick([asset])

    return
  }

  chosen.value = checked
    ? [...chosen.value, asset]
    : chosen.value.filter((item) => item.id !== asset.id)
}

function pick(assets: Asset[]): void {
  if (assets.length === 0) return

  emit('pick', assets)
  open.value = false
}
</script>

<template>
  <AppDialog v-model:open="open" :title="t('panel.media.chooseTitle', { name: label })" width="l">
    <div class="media-picker">
      <div class="media-picker__filters">
        <SearchBox
          v-model="list.search.value"
          class="media-picker__search"
          :label="t('panel.media.search')"
          aria-controls="media-picker-results"
        />
        <SegmentedControl
          v-if="kinds.length > 1"
          v-model="list.kind.value"
          name="media-picker-kind"
          :label="t('panel.media.kind')"
          :options="kindOptions"
        />
      </div>

      <div v-if="trail.length > 0 && list.search.value.trim() !== ''" class="media-picker__scope">
        <label class="media-picker__switch">
          <input v-model="list.searchInFolder.value" type="checkbox" />
          {{ t('panel.media.folders.searchInFolder', { name: trail.at(-1)?.name }) }}
        </label>
      </div>

      <FolderBreadcrumb
        v-if="library.folders.value.length > 0"
        :trail="trail"
        @open="(id) => (folder = id)"
      />

      <div id="media-picker-results" class="media-picker__results" :aria-busy="list.loading.value">
        <FolderTiles
          v-if="subfolders.length > 0"
          :folders="subfolders"
          @open="(item) => (folder = item.id)"
        />
        <p v-if="list.failed.value" class="media-picker__empty" role="alert">
          {{ t('panel.media.loadFailed') }}
        </p>
        <div v-else-if="!list.loaded.value" class="media-picker__skeletons">
          <AppSkeleton v-for="index in 8" :key="index" height="9rem" />
        </div>
        <MediaGrid
          v-else-if="list.assets.value.length > 0"
          :assets="list.assets.value"
          :mode="multiple ? 'multiple' : 'single'"
          :selected="chosen.map((asset) => asset.id)"
          :disabled="exclude"
          @toggle="toggle"
        />
        <p v-else-if="!list.loading.value && subfolders.length === 0" class="media-picker__empty">
          {{
            list.search.value.trim() === ''
              ? t('panel.media.emptyKinds')
              : t('panel.media.noMatches', { query: list.search.value.trim() })
          }}
        </p>
        <AppButton
          v-if="list.more.value"
          class="media-picker__more"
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

      <footer class="media-picker__actions">
        <AppButton variant="secondary" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton v-if="multiple" :disabled="chosen.length === 0" @click="pick(chosen)">
          {{ t('panel.media.add', chosen.length) }}
        </AppButton>
      </footer>
    </div>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.media-picker {
  display: grid;
  gap: var(--space-s);

  &__filters {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  &__search {
    flex: 1 1 14rem;
  }

  // A steady height, so the dialog does not jump while results change.
  &__results {
    display: grid;
    align-content: start;
    gap: var(--space-s);
    height: min(30rem, 52vh);
    overflow-y: auto;
    padding: 2px;
  }

  &__skeletons {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr));
    gap: var(--space-s);
  }

  &__empty {
    margin: 0;
    padding: var(--space-s);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__more {
    justify-self: center;
  }

  &__switch {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
    cursor: pointer;
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
