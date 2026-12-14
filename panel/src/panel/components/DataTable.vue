<script setup lang="ts" generic="T">
import { ArrowDown, ArrowUp, ArrowUpDown } from '@lucide/vue'
import { computed, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import { ariaSortOf, nextColumnSort, type ColumnSort } from '../content/columnSort'

/** A column of a `DataTable`. */
export interface DataTableColumn {
  /** Names the column's slots (`cell-{key}`, `skeleton-{key}`) and, by default, the row's value it shows. */
  key: string
  label: string
  /** The key the list sorts by when its header is clicked; leave it out for a column that does not sort. */
  sortBy?: string | null
  /** The column that names each row: it takes the free width and cuts what overflows. */
  primary?: boolean
}

/**
 * The panel's table of items, as the record list shows them: headers
 * that stay in view, some sorting the list (ascending, descending, then
 * back to the default order, through `v-model:sort`), rows that open when
 * clicked, optional ticking through `v-model:selected` with a header box
 * that ticks them all, skeleton rows while the first page loads, the
 * `empty` slot when there is nothing, and Show more under it while
 * `total` says there are more. It never loads anything: the screen loads,
 * sorts, and pages, and fills cells through `cell-{key}` slots (by default
 * the row's value as text). A screen that reorders its rows passes
 * `reorderable` and gives the exposed `body` to `useReorderableList`, with
 * its handles in the `leading` slot. A picture of each row goes in the
 * `thumbnail` slot, before the columns and under no header. With
 * `onRowDrag`, each row can be dragged elsewhere, such as a file onto a
 * folder.
 */
const props = withDefaults(
  defineProps<{
    columns: readonly DataTableColumn[]
    rows: readonly T[]
    /** A stable, unique key for each row, which `selected` holds. */
    rowKey: (row: T) => string
    /** What a row is called, in the label of its checkbox; its key by default. */
    rowLabel?: (row: T) => string
    /** Whether rows can be ticked, with a checkbox column. */
    selectable?: boolean
    /** Whether the first page is loading: without rows yet, skeleton rows show. */
    loading?: boolean
    /** How many skeleton rows show while loading. */
    skeletonRows?: number
    /** How many items the whole list holds; Show more shows while fewer rows are loaded. */
    total?: number
    /** Whether more rows are loading, which keeps Show more busy. */
    loadingMore?: boolean
    /** Keeps the selection from changing, such as while an action runs on it. */
    disabled?: boolean
    /** Whether rows are moved with `useReorderableList` on the exposed `body`. */
    reorderable?: boolean
    /** The key of the row being moved from the keyboard, which stands out. */
    picked?: string | null
    /** Called with a row clicked outside its links, buttons, and checkbox; rows look clickable only with it. */
    onOpen?: (row: T) => void
    /** Called when a row starts being dragged; rows are draggable only with it. */
    onRowDrag?: (row: T, event: DragEvent) => void
    /** Called when a dragged row is dropped or let go. */
    onRowDragEnd?: () => void
  }>(),
  {
    rowLabel: undefined,
    selectable: false,
    loading: false,
    skeletonRows: 6,
    total: 0,
    loadingMore: false,
    disabled: false,
    reorderable: false,
    picked: null,
    onOpen: undefined,
    onRowDrag: undefined,
    onRowDragEnd: undefined,
  },
)

const sort = defineModel<ColumnSort | null>('sort', { default: null })
const selected = defineModel<string[]>('selected', { default: () => [] })
const emit = defineEmits<{ more: [] }>()

defineSlots<
  {
    /** A row's cell of the column `key`. */
    [cell: `cell-${string}`]: (props: { row: T; index: number }) => unknown
    /** A skeleton row's cell of the column `key`, while loading. */
    [skeleton: `skeleton-${string}`]: (props: { index: number }) => unknown
  } & {
    /** A cell before the others in each row, such as a drag handle. */
    leading?: (props: { row: T; index: number }) => unknown
    /** The header of the leading cells, such as a name for screen readers. */
    'leading-header'?: () => unknown
    /** A picture of the row, before its first column: no header names it. */
    thumbnail?: (props: { row: T; index: number }) => unknown
    /** What stands for the picture in a skeleton row, while loading. */
    'thumbnail-skeleton'?: () => unknown
    /** What shows instead of the table when there are no rows and nothing loads. */
    empty?: () => unknown
    /** Beside Show more, such as a hint about the rows not loaded. */
    more?: () => unknown
  }
>()

const { t } = useI18n()
const body = useTemplateRef<HTMLTableSectionElement>('body')

defineExpose({
  /** The `tbody` of the rows, for `useReorderableList`. */
  body,
})

const keys = computed(() => props.rows.map((row) => props.rowKey(row)))
const ticked = computed(() => new Set(selected.value))
const allSelected = computed(
  () => keys.value.length > 0 && keys.value.every((key) => ticked.value.has(key)),
)
const someSelected = computed(
  () => !allSelected.value && keys.value.some((key) => ticked.value.has(key)),
)

function labelOf(row: T): string {
  return props.rowLabel ? props.rowLabel(row) : props.rowKey(row)
}

function toggle(key: string, checked: boolean): void {
  selected.value = checked
    ? [...selected.value.filter((item) => item !== key), key]
    : selected.value.filter((item) => item !== key)
}

function toggleAll(checked: boolean): void {
  selected.value = checked ? [...keys.value] : []
}

/** What clicking a sortable header does next, for its tooltip. */
function sortHint(column: string, key: string): string {
  const next = nextColumnSort(sort.value, key)

  if (!next) return t('panel.table.sort.reset')

  return t(next.descending ? 'panel.table.sort.descending' : 'panel.table.sort.ascending', {
    column,
  })
}

function sortIcon(key: string) {
  const state = ariaSortOf(sort.value, key)

  if (state === 'none') return ArrowUpDown

  return state === 'ascending' ? ArrowUp : ArrowDown
}

/** The row's value of a column, as text, for a cell without its own slot. */
function valueOf(row: T, key: string): string {
  const value = (row as Record<string, unknown>)[key]

  return value === null || value === undefined ? '' : String(value)
}

/** Opens a row when it is clicked; its links and buttons serve the keyboard. */
function openRow(event: MouseEvent, row: T): void {
  if ((event.target as HTMLElement).closest('a, button, input, .data-table__check-cell')) return

  props.onOpen?.(row)
}
</script>

<template>
  <div class="data-table">
    <div v-if="rows.length > 0 || loading" class="data-table__scroll">
      <table class="data-table__table">
        <thead>
          <tr>
            <td v-if="$slots.leading" class="data-table__leading-cell">
              <slot name="leading-header" />
            </td>
            <td v-if="selectable" class="data-table__check-cell">
              <input
                type="checkbox"
                :checked="allSelected"
                :indeterminate="someSelected"
                :disabled="disabled || rows.length === 0"
                :aria-label="t('panel.table.selectAll', { n: rows.length }, rows.length)"
                @change="toggleAll(($event.target as HTMLInputElement).checked)"
              />
            </td>
            <td v-if="$slots.thumbnail" class="data-table__thumbnail-cell" />
            <th
              v-for="column in columns"
              :key="column.key"
              scope="col"
              :aria-sort="column.sortBy ? ariaSortOf(sort, column.sortBy) : undefined"
            >
              <AppTooltip
                v-if="column.sortBy"
                v-slot="{ id }"
                :text="sortHint(column.label, column.sortBy)"
              >
                <button
                  :aria-describedby="id"
                  type="button"
                  class="data-table__sort"
                  :class="{ 'data-table__sort--active': sort?.key === column.sortBy }"
                  @click="sort = nextColumnSort(sort, column.sortBy)"
                >
                  {{ column.label }}
                  <AppIcon
                    class="data-table__sort-icon"
                    :icon="sortIcon(column.sortBy)"
                    :size="13"
                  />
                </button>
              </AppTooltip>
              <template v-else>{{ column.label }}</template>
            </th>
          </tr>
        </thead>
        <tbody v-if="rows.length === 0">
          <tr v-for="index in skeletonRows" :key="index">
            <td v-if="$slots.leading" class="data-table__leading-cell" />
            <td v-if="selectable" class="data-table__check-cell" />
            <td v-if="$slots.thumbnail" class="data-table__thumbnail-cell">
              <slot name="thumbnail-skeleton" />
            </td>
            <td
              v-for="column in columns"
              :key="column.key"
              :class="{ 'data-table__primary-cell': column.primary }"
            >
              <slot :name="`skeleton-${column.key}`" :index="index">
                <AppSkeleton :width="column.primary ? `${40 + ((index * 17) % 45)}%` : '4.5rem'" />
              </slot>
            </td>
          </tr>
        </tbody>
        <tbody v-else ref="body">
          <tr
            v-for="(row, index) in rows"
            :key="keys[index]"
            class="data-table__row"
            :class="{
              'data-table__row--clickable': onOpen !== undefined,
              'data-table__row--selected': selectable && ticked.has(keys[index] ?? ''),
              'data-table__row--picked': picked !== null && picked === keys[index],
            }"
            :data-reorder-item="reorderable ? '' : undefined"
            :draggable="onRowDrag !== undefined || undefined"
            @click="openRow($event, row)"
            @dragstart="onRowDrag?.(row, $event)"
            @dragend="onRowDragEnd?.()"
          >
            <td v-if="$slots.leading" class="data-table__leading-cell">
              <slot name="leading" :row="row" :index="index" />
            </td>
            <td v-if="selectable" class="data-table__check-cell">
              <input
                type="checkbox"
                :checked="ticked.has(keys[index] ?? '')"
                :disabled="disabled"
                :aria-label="t('panel.table.select', { title: labelOf(row) })"
                @change="toggle(keys[index] ?? '', ($event.target as HTMLInputElement).checked)"
              />
            </td>
            <td v-if="$slots.thumbnail" class="data-table__thumbnail-cell">
              <slot name="thumbnail" :row="row" :index="index" />
            </td>
            <td
              v-for="column in columns"
              :key="column.key"
              :class="{ 'data-table__primary-cell': column.primary }"
            >
              <slot :name="`cell-${column.key}`" :row="row" :index="index">
                {{ valueOf(row, column.key) }}
              </slot>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <slot v-else name="empty" />
    <div v-if="rows.length > 0 && rows.length < total" class="data-table__more">
      <AppButton variant="secondary" :busy="loadingMore" @click="emit('more')">
        {{ t('panel.table.more', { count: total - rows.length }) }}
      </AppButton>
      <slot name="more" />
    </div>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.data-table {
  &__scroll {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;

    // The headers stay in view while the list scrolls.
    thead th,
    thead td {
      position: sticky;
      top: 0;
      z-index: 1;
      background: var(--color-background);
    }
  }

  &__check-cell {
    width: 2.25rem;
    cursor: default;
  }

  &__leading-cell {
    width: 1.75rem;
    cursor: default;

    // First in the row, what follows it stays close.
    tbody & {
      padding-right: 0;
    }
  }

  // As narrow as the picture, which stays close to the column it goes with.
  &__thumbnail-cell {
    width: 1px;

    thead &,
    tbody & {
      padding-right: 0;
    }
  }

  // A header that sorts: the whole label is the button, with its direction after it.
  &__sort {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    margin: 0 calc(-1 * var(--space-2xs));
    padding: 0 var(--space-2xs);
    font: inherit;
    color: inherit;
    cursor: pointer;
    background: none;
    border: 0;
    border-radius: 4px;

    &:hover,
    &--active {
      color: var(--color-text);
    }
  }

  &__sort-icon {
    opacity: 0.5;

    .data-table__sort:hover &,
    .data-table__sort--active & {
      opacity: 1;
    }
  }

  &__row {
    &--clickable {
      cursor: pointer;
    }

    &--clickable:hover td,
    &--selected td {
      background: var(--color-hover);
    }

    &--picked td,
    &.reorder-dragging td {
      background: var(--color-accent-soft);
    }

    // Set by SortableJS on the place the dragged row would land.
    &.reorder-ghost td {
      background: var(--color-accent-soft);
      opacity: 0.6;
    }
  }

  &__primary-cell {
    width: 40%;
    max-width: 24rem;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  &__more {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-s) var(--space-m);
    align-items: center;
    padding-top: var(--space-m);
  }
}
</style>
