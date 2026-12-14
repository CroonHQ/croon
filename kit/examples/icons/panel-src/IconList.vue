<script setup lang="ts">
import {
  DataTable,
  EmptyState,
  SearchBox,
  useDateFormat,
  type ColumnSort,
  type DataTableColumn,
} from '@croon/panel'
import { Shapes } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import IconPreview from './IconPreview.vue'
import { useIcons, type Icon } from './icons'

/**
 * The icons of the set in the panel's table: searched by name or label,
 * sorted by a column's header, each row opening the icon's form.
 */
const emit = defineEmits<{ open: [icon: Icon] }>()

const { t } = useI18n()
const { relative } = useDateFormat()
const { icons, settings, failed } = useIcons()
const search = ref('')
const sort = ref<ColumnSort | null>(null)

const columns = computed<DataTableColumn[]>(() => [
  { key: 'preview', label: t('icons.fields.preview') },
  { key: 'label', label: t('icons.fields.label'), sortBy: 'label', primary: true },
  { key: 'name', label: t('icons.fields.name'), sortBy: 'name' },
  { key: 'updatedAt', label: t('icons.fields.updated'), sortBy: 'updatedAt' },
])

const rows = computed(() => {
  const query = search.value.trim().toLowerCase()
  const found = (icons.value ?? []).filter(
    (icon) => icon.name.includes(query) || icon.label.toLowerCase().includes(query),
  )
  const by = sort.value

  if (by === null) return found

  const key = by.key as 'label' | 'name' | 'updatedAt'
  const sorted = [...found].sort((a, b) => a[key].localeCompare(b[key]))

  return by.descending ? sorted.reverse() : sorted
})
</script>

<template>
  <div class="icon-list">
    <SearchBox v-model="search" class="icon-list__search" :label="t('icons.search')" />

    <DataTable
      v-model:sort="sort"
      :columns="columns"
      :rows="rows"
      :row-key="(icon) => icon.name"
      :loading="icons === null && !failed"
      :on-open="(icon) => emit('open', icon)"
    >
      <template #cell-preview="{ row }">
        <IconPreview :svg="row.svg" :size="settings.previewSize" />
      </template>
      <template #cell-updatedAt="{ row }">{{ relative(row.updatedAt) }}</template>
      <template #empty>
        <EmptyState
          :icon="Shapes"
          :title="search === '' ? t('icons.empty.title') : t('icons.empty.noMatch')"
          :text="search === '' ? t('icons.empty.text') : undefined"
        />
      </template>
    </DataTable>
  </div>
</template>

<style lang="scss" scoped>
.icon-list {
  display: grid;
  gap: var(--space-m);

  &__search {
    max-width: 20rem;
  }
}
</style>
