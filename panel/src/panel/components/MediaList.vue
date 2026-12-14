<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import type { ColumnSort } from '../content/columnSort'
import { fileExtension, formatBytes } from '../media/assets'
import type { Asset } from '../media/types'
import { useDateFormat } from '../preferences/usePreferences'
import AssetThumbnail from './AssetThumbnail.vue'
import DataTable, { type DataTableColumn } from './DataTable.vue'

/**
 * Assets as a table, for what a grid of pictures does not show: the type,
 * the dimensions, the weight, whether an image has alt text in the
 * project's primary language, and when it was uploaded, plus each one's
 * folder while a search covers the whole library (`folderName`). A row
 * opens its asset (`open`); with `manage`, rows have checkboxes
 * (`v-model:selected`) and can be dragged onto a folder (`drag`). The
 * name, type, size, alt text, and upload date headers sort the list
 * (`v-model:sort`, keyed as `assets.list` sorts), which the screen loads.
 */
const props = withDefaults(
  defineProps<{
    assets: readonly Asset[]
    primaryLocale: string
    manage?: boolean
    loading?: boolean
    /** The name of an asset's folder; the column shows only with it. */
    folderName?: (folder: string | null) => string
  }>(),
  { manage: false, loading: false, folderName: undefined },
)

const selected = defineModel<string[]>('selected', { default: () => [] })
const sort = defineModel<ColumnSort | null>('sort', { default: null })
const emit = defineEmits<{
  open: [asset: Asset]
  drag: [asset: Asset, event: DragEvent]
  dragEnd: []
}>()
const { t, locale } = useI18n()
const dates = useDateFormat()

const columns = computed((): DataTableColumn[] => [
  { key: 'name', label: t('panel.media.columns.name'), sortBy: 'name', primary: true },
  { key: 'type', label: t('panel.media.columns.type'), sortBy: 'type' },
  { key: 'dimensions', label: t('panel.media.columns.dimensions') },
  { key: 'size', label: t('panel.media.columns.size'), sortBy: 'size' },
  { key: 'alt', label: t('panel.media.columns.alt'), sortBy: 'alt' },
  { key: 'uploaded', label: t('panel.media.columns.uploaded'), sortBy: 'createdAt' },
  ...(props.folderName ? [{ key: 'folder', label: t('panel.media.columns.folder') }] : []),
])

/** Only images need alt text: other files have none to miss. */
function altOf(asset: Asset): string | null {
  return asset.kind === 'image' ? (asset.alt[props.primaryLocale]?.trim() ?? '') : null
}
</script>

<template>
  <DataTable
    v-model:selected="selected"
    v-model:sort="sort"
    class="media-list"
    :columns="columns"
    :rows="assets"
    :row-key="(asset) => asset.id"
    :row-label="(asset) => asset.name"
    :selectable="manage"
    :loading="loading"
    :skeleton-rows="8"
    :on-open="(asset) => emit('open', asset)"
    :on-row-drag="manage ? (asset, event) => emit('drag', asset, event) : undefined"
    :on-row-drag-end="manage ? () => emit('dragEnd') : undefined"
  >
    <template #thumbnail="{ row }">
      <AssetThumbnail class="media-list__picture" :asset="row" sizes="2.25rem" />
    </template>
    <template #thumbnail-skeleton>
      <AppSkeleton class="media-list__picture" width="2.25rem" height="2.25rem" />
    </template>
    <template #cell-name="{ row }">
      <span class="media-list__name">
        <button type="button" class="media-list__open" @click="emit('open', row)">
          {{ row.name }}
        </button>
        <span v-if="row.sample" class="media-list__sample">{{ t('panel.media.sample') }}</span>
      </span>
    </template>
    <template #cell-type="{ row }">{{ fileExtension(row.file).toUpperCase() }}</template>
    <template #cell-dimensions="{ row }">
      <template v-if="row.width && row.height">
        {{ t('panel.media.dimensions', { width: row.width, height: row.height }) }}
      </template>
      <span v-else class="media-list__none">
        <span aria-hidden="true">–</span>
        <span class="visually-hidden">{{ t('panel.records.noValue') }}</span>
      </span>
    </template>
    <template #cell-size="{ row }">{{ formatBytes(row.size, locale) }}</template>
    <template #cell-alt="{ row }">
      <span v-if="altOf(row) === null" class="media-list__none">
        <span aria-hidden="true">–</span>
        <span class="visually-hidden">{{ t('panel.records.noValue') }}</span>
      </span>
      <span v-else-if="altOf(row) === ''" class="media-list__none">
        {{ t('panel.media.noAlt') }}
      </span>
      <AppTooltip v-else :text="altOf(row) ?? ''" truncated>
        <span class="media-list__alt">{{ altOf(row) }}</span>
      </AppTooltip>
    </template>
    <template #cell-uploaded="{ row }">{{ dates.relative(row.createdAt) }}</template>
    <template #cell-folder="{ row }">{{ folderName?.(row.folder) }}</template>
  </DataTable>
</template>

<style lang="scss" scoped>
.media-list {
  &__name {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-width: 0;
  }

  &__picture {
    width: 2.25rem;
    height: 2.25rem;
    border-radius: var(--radius);

    // The kind's icon alone: no room for its extension, which Type shows.
    :deep(.asset-thumbnail__extension) {
      display: none;
    }
  }

  &__open {
    min-width: 0;
    overflow: hidden;
    padding: 0;
    font: inherit;
    font-weight: 500;
    color: var(--color-text);
    text-align: left;
    text-overflow: ellipsis;
    cursor: pointer;
    background: none;
    border: 0;
    border-radius: 4px;

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__sample {
    flex: none;
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__alt {
    display: inline-block;
    max-width: 14rem;
    overflow: hidden;
    text-overflow: ellipsis;
    vertical-align: bottom;
  }

  &__none {
    color: var(--color-faint);
  }
}
</style>
