<script setup lang="ts">
import {
  Columns3,
  DatabaseMinus,
  DatabaseZap,
  FunnelX,
  Languages,
  ListFilter,
  Plus,
  SearchX,
} from '@lucide/vue'
import { computed, onBeforeUnmount, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import { moveIndex } from '../../shared/reorder'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useReorderableList } from '../../shared/useReorderableList'
import { useMediaQuery } from '../../shared/useMediaQuery'
import ListColumnsDialog from '../builder/ListColumnsDialog.vue'
import { useSession } from '../auth/session'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import DataTable, { type DataTableColumn } from '../components/DataTable.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import RecordBulkBar from '../components/RecordBulkBar.vue'
import RecordFilterChips from '../components/RecordFilterChips.vue'
import RecordFilterDialog from '../components/RecordFilterDialog.vue'
import RecordListCell from '../components/RecordListCell.vue'
import RecordListStatus from '../components/RecordListStatus.vue'
import RecordPreview from '../components/RecordPreview.vue'
import SearchBox from '../components/SearchBox.vue'
import {
  columnSortFrom,
  formatColumnSort,
  sortKeyOf,
  sortsByColumn,
  titleSortKey,
  UPDATED_KEY,
  type ColumnSort,
} from '../content/columnSort'
import {
  builtInColumns,
  cellOf,
  columnsFor,
  filledLocales,
  isRelationColumn,
  listColumns,
  titleField,
  type Cell,
} from '../content/listColumns'
import { placeOf, reorderMode } from '../content/manualOrder'
import {
  addFilter,
  apiFilter,
  filtersFrom,
  withFilters,
  type RecordFilter,
} from '../content/recordFilters'
import { modelRecordIds } from '../content/initialData'
import { localesOf } from '../content/recordLocales'
import { previewOf, rememberPreviews } from '../content/recordPreviews'
import { recordTitle } from '../content/recordTitle'
import type { ListedSchedule } from '../content/schedule'
import type { EditorRecord } from '../content/types'
import { useInitialData } from '../content/useInitialData'
import type { Asset } from '../media/types'
import { useDateFormat, usePreferences } from '../preferences/usePreferences'
import {
  recordListMarks,
  registries,
  type RecordListMark,
  type RecordListQuery,
} from '../registries'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import { missingLocales } from '../schema/modelOptions'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'

/**
 * The records of a collection, in its model's default order: title (after
 * the record's preview image, when the model has one), the columns the
 * person or the model chooses (or a few short fields), the record's
 * languages (filled ones stand out), status, and last change, each
 * built-in column unless left out (a relation column shows the title of
 * the record it links to, with "+N" for more, named by `records.list` for
 * the page). A model that needs every language
 * flags the records that still lack one. Columns opens the person's own
 * choice for this model. A search above the list finds records by title on
 * the server, and people who may publish or delete tick the records listed
 * to act on them together. Clicking the header of a column whose values
 * sort (the title, sortable fields, and the last change) sorts the list by
 * it on the server, ascending, then descending, then back to the default
 * order; the sort is the person's own, kept in the page address
 * (`?sort=-price`). A model with a manual order is never sorted by
 * columns (`sortsByColumn`): people who may edit its records drag them
 * into place by their handles (or move them from the keyboard), each drop
 * saved with `records.move` and put back if that fails; only while the
 * list shows the whole order, without a search or filters.
 * Filter adds conditions on the status, the record dates, fields, or, in
 * a model that has samples, on whether records are sample content
 * (`content/recordFilters.ts`), shown as chips that remove them one by one
 * or all at once; the server applies them with the search, the sort, and
 * paging, and they live in the page address like the sort, never in the
 * model, so they change nothing sites receive.
 * A record with a planned publication or unpublication shows a calendar
 * beside its status, saying when (or that a planned change failed). On a
 * phone the status sits under the title, so it shows without scrolling.
 * Records move among those loaded: one goes further down once more are
 * shown. Packages add actions to the header (`registries.listActions`),
 * given what the list shows, such as Pro's Export. A singleton has no
 * list: it opens its record.
 */
const PAGE_SIZE = 50
/** How long typing pauses before searching, in milliseconds. */
const SEARCH_DELAY = 250
/** The longest search `records.list` takes. */
const SEARCH_LENGTH = 100

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const preferences = usePreferences()
const dates = useDateFormat()
const toasts = useToasts()
const columnsOpen = ref(false)
const filtersOpen = ref(false)

const model = computed(() => schema.modelByApiKey(String(route.params.model)))
/** The field being converted, which keeps the model's records from being written. */
const convertingField = computed(() =>
  model.value ? schema.convertingField(model.value) : undefined,
)
/** The block model that field belongs to, when the records hold its blocks. */
const convertingBlock = computed(() =>
  model.value ? schema.convertingBlock(model.value) : undefined,
)
const migrating = computed(() => (model.value ? schema.isMigrating(model.value) : false))
const records = shallowRef<EditorRecord[]>([])
/** Marks a package sets on rows (`registries.recordListMarks`), such as who is editing a record. */
const marks = shallowRef<Readonly<Record<string, RecordListMark>>>({})
const listedIds = computed(() => idsOf(records.value))

function setMarks(next: Readonly<Record<string, RecordListMark>>): void {
  marks.value = next
}
/** What is typed in the search field, and the text the list last searched for. */
const query = ref('')
const search = ref('')
const selected = ref<string[]>([])
const bulkBusy = ref(false)
/** The titles of the records the relation columns link to, by record ID, as the server names them. */
const linkedTitles = shallowRef<Record<string, string | null>>({})
/** What is planned for the records loaded, by record ID, as `records.list` says. */
const schedules = shallowRef<Record<string, ListedSchedule>>({})
/** The records of the list marked as initial data, as `records.list` says it to those who manage the schema. */
const markedAsInitialData = ref<ReadonlySet<string>>(new Set())
const total = ref(0)
/** Whether the model has sample records, listed or not, as `records.list` says. */
const hasSamples = ref(false)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const loadingMore = ref(false)
const firstLoad = computed(() => loadState.value === 'loading' && !loadingMore.value)
const showSkeleton = useDelayedFlag(firstLoad)
const locales = computed(() => schema.localeCodes.value)
const publicLocales = computed(() =>
  (schema.schema.value?.locales ?? [])
    .filter((item) => item.status === 'public')
    .map((item) => item.code),
)
const primaryLocale = computed(() => locales.value[0] ?? 'en')
const chosenColumns = computed(() =>
  model.value ? columnsFor(model.value, preferences.preferences.value.listColumns) : undefined,
)
const columns = computed(() => (model.value ? listColumns(model.value, chosenColumns.value) : []))
/** The relation columns, whose linked records the server names with each page. */
const linkedFields = computed(() =>
  columns.value.filter(isRelationColumn).map((column) => column.id),
)
const builtIn = computed(() =>
  model.value
    ? builtInColumns(chosenColumns.value)
    : { languages: false, status: false, updated: false },
)
const showLocales = computed(
  () =>
    builtIn.value.languages &&
    locales.value.length > 1 &&
    model.value?.fields.some((field) => field.localized) === true,
)
/** "Now" for relative times, refreshed with each load. */
const now = ref(new Date())

/** The person's sort by a column, from the page address; null for the model's default order. */
const sort = computed(() => (model.value ? columnSortFrom(route.query.sort, model.value) : null))

/** The person's filters, from the page address. */
const filters = computed<RecordFilter[]>(() =>
  model.value ? filtersFrom(route.query, model.value) : [],
)
/** The filters as `records.list` takes them, days read in the person's time zone. */
const filterInput = computed(() =>
  model.value ? apiFilter(filters.value, model.value, dates.display.value.timeZone) : {},
)

/** What the list shows, for the actions packages add to its header. */
const listQuery = computed<RecordListQuery>(() => ({
  ...(search.value === '' ? {} : { search: search.value }),
  ...(sort.value ? { sort: formatColumnSort(sort.value) } : {}),
  ...(filters.value.length > 0 ? { filter: filterInput.value } : {}),
  columns: { fields: columns.value.map((column) => column.id), ...builtIn.value },
}))

/** Shows the list with `next` as its filters, in the page address, replacing its history entry. */
function setFilters(next: readonly RecordFilter[]): void {
  void router.replace({ query: withFilters(route.query, next) })
}

/** On a phone the status column would be out of view, so it shows under each title instead. */
const phone = useMediaQuery('(width < 40rem)')

/** The table's columns: the title, then the chosen ones, then the built-in ones shown. */
const tableColumns = computed<DataTableColumn[]>(() => {
  const current = model.value

  if (!current) return []

  const sortable = sortsByColumn(current)

  return [
    {
      key: 'title',
      label: titleField(current)?.label ?? t('panel.records.title'),
      sortBy: sortable ? titleSortKey(current) : null,
      primary: true,
    },
    ...columns.value.map((column) => ({
      key: column.id,
      label: column.label,
      sortBy: sortable ? sortKeyOf(current, column) : null,
    })),
    ...(showLocales.value ? [{ key: 'languages', label: t('panel.records.languages') }] : []),
    ...(builtIn.value.status && !phone.value
      ? [{ key: 'status', label: t('panel.records.status') }]
      : []),
    ...(builtIn.value.updated
      ? [
          {
            key: 'updated',
            label: t('panel.records.updated'),
            sortBy: sortable ? UPDATED_KEY : null,
          },
        ]
      : []),
  ]
})

/** Sorts the list as `next` says, in the page address, replacing its history entry. */
function setSort(next: ColumnSort | null): void {
  const query = { ...route.query }
  const value = formatColumnSort(next)

  delete query.sort
  void router.replace({ query: value === undefined ? query : { ...query, sort: value } })
}

/** Each record with what its row shows. */
const rows = computed(() => {
  const current = model.value

  if (!current) return []

  return records.value.map((record) => ({
    record,
    title: recordTitle(record, current, primaryLocale.value),
    cells: Object.fromEntries(
      columns.value.map((column) => [
        column.id,
        cellOf(column, record, primaryLocale.value, {
          titles: linkedTitles.value,
          hidden: t('panel.relations.hidden'),
          untitled: t('panel.records.untitled'),
        }),
      ]),
    ) as Record<string, Cell>,
    locales: localesOf(record, locales.value),
    preview: current.previewImageField ? previewOf(record.id) : null,
    missing: missingLocales(current, localesOf(record, locales.value), publicLocales.value),
    filled: showLocales.value
      ? filledLocales(record, current, localesOf(record, locales.value))
      : [],
  }))
})

/** Whether records can be dragged into place now, or why not (see `reorderMode`). */
const ordering = computed(() =>
  reorderMode({
    manual: model.value?.defaultOrder?.by === 'manual',
    canEdit: model.value !== undefined && session.canContent(model.value.id, 'edit'),
    converting: convertingField.value !== undefined || migrating.value,
    searching: query.value.trim() !== '' || search.value !== '',
    filtering: filters.value.length > 0,
  }),
)
const draggable = computed(() => ordering.value === 'ready')

/** The order before the move being made, to put back if saving it fails. */
let unsaved: EditorRecord[] | null = null

function idsOf(items: readonly EditorRecord[]): string[] {
  return items.map((record) => record.id)
}

const table = useTemplateRef('table')
const reorder = useReorderableList({
  list: computed(() => table.value?.body),
  keys: () => idsOf(records.value),
  name: (id) =>
    rows.value.find((row) => row.record.id === id)?.title || t('panel.records.untitled'),
  move: (from, to) => {
    unsaved ??= records.value
    records.value = moveIndex(records.value, from, to)
  },
  drop: (id) => saveOrder(id),
})

/** Saves where a record was dropped, unless it is back where it was. */
async function saveOrder(id: string): Promise<void> {
  const before = unsaved
  const after = placeOf(idsOf(records.value), id)

  unsaved = null

  if (!before || after === undefined || after === placeOf(idsOf(before), id)) return

  try {
    await operation('records.move', { id, after })
  } catch {
    records.value = before
    toasts.show(t('panel.records.order.failed'), 'error')
  }
}

const initialData = useInitialData()
/** Ticking needs an action to take, and a model whose records can be written. */
const selectable = computed(
  () =>
    model.value !== undefined &&
    model.value.kind !== 'singleton' &&
    convertingField.value === undefined &&
    !migrating.value &&
    (session.canContent(model.value.id, 'publish') ||
      session.canContent(model.value.id, 'create') ||
      session.canContent(model.value.id, 'delete') ||
      (session.canContent(model.value.id, 'edit') &&
        records.value.some((record) => record.sample)) ||
      initialData.allowed.value),
)
/** Only records on the list can be acted on, so a search never hides what is ticked. */
const selectedRecords = computed(() =>
  records.value.filter((record) => selected.value.includes(record.id)),
)

/** Reads the list again after an action, keeping ticked the records it did not reach. */
function afterBulk(remaining: string[]): void {
  selected.value = remaining
  void load()
}

const initialDataItems = computed<ActionMenuItem<'mark' | 'unmark'>[]>(() => [
  { key: 'mark', label: t('panel.records.initialData.markAll'), icon: DatabaseZap },
  { key: 'unmark', label: t('panel.records.initialData.unmarkAll'), icon: DatabaseMinus },
])
/** The whole-model action chosen, kept while its dialog closes so its words stay. */
const initialDataChoice = ref<'mark' | 'unmark'>('mark')
const confirmingInitialData = ref(false)
/** Whether a whole-model run is going: the list waits, without the selection bar. */
const markingModel = ref(false)
/** Whether the list waits for an action on its records, of the bar or of the model. */
const listBusy = computed(() => bulkBusy.value || markingModel.value)

function chooseInitialData(key: 'mark' | 'unmark'): void {
  initialDataChoice.value = key
  confirmingInitialData.value = true
}

/**
 * Marks every record of the model as initial data, or takes the mark off,
 * whatever the search and filters show.
 */
async function runInitialData(marking: boolean): Promise<void> {
  if (!model.value) return

  confirmingInitialData.value = false
  markingModel.value = true

  try {
    await initialData.run(await modelRecordIds(model.value.id), marking)
  } catch {
    toasts.show(t('panel.errors.unexpected'), 'error')
  } finally {
    markingModel.value = false
  }

  void load()
}

/** What the list says of where a record stands. */
function statusOf(record: EditorRecord) {
  return {
    status: record.status,
    publishOnSave: model.value?.publishOnSave,
    scheduleNote: schedules.value[record.id] ? scheduleNote(record.id) : null,
    scheduleFailed: schedules.value[record.id]?.failed,
  }
}

/** What is planned for a record of the list (by ID), in words; empty for nothing. */
function scheduleNote(id: string): string {
  const schedule = schedules.value[id]

  if (!schedule) return ''
  if (schedule.failed) return t('panel.records.schedule.listFailed')

  return [
    schedule.publishAt
      ? t('panel.records.schedule.listPublishes', { date: dates.dateTime(schedule.publishAt) })
      : '',
    schedule.unpublishAt
      ? t('panel.records.schedule.listUnpublishes', { date: dates.dateTime(schedule.unpublishAt) })
      : '',
  ]
    .filter((note) => note !== '')
    .join(' · ')
}

/** Only the latest load may update the list: earlier replies arrive too late. */
let latestLoad = 0
let searchTimer: ReturnType<typeof setTimeout> | undefined

async function load(offset = 0): Promise<void> {
  const current = model.value
  const request = ++latestLoad

  if (!current) return

  loadState.value = 'loading'
  loadingMore.value = offset > 0
  unsaved = null

  if (offset === 0) {
    records.value = []
    linkedTitles.value = {}
    schedules.value = {}
    markedAsInitialData.value = new Set()
    total.value = 0
  }

  try {
    const result = await operation<{
      records: EditorRecord[]
      total: number
      previews?: Record<string, Asset | null>
      linkedTitles?: Record<string, string | null>
      schedules?: Record<string, ListedSchedule>
      initialData?: string[]
      hasSamples: boolean
    }>('records.list', {
      modelId: current.id,
      limit: PAGE_SIZE,
      offset,
      ...(search.value === '' ? {} : { search: search.value }),
      ...(sort.value ? { sort: formatColumnSort(sort.value) } : {}),
      ...(filters.value.length > 0 ? { filter: filterInput.value } : {}),
      ...(linkedFields.value.length > 0 ? { linked: linkedFields.value } : {}),
    })

    if (request !== latestLoad) return

    rememberPreviews(result.previews)

    // A singleton has one record: open it, or start it.
    if (current.kind === 'singleton') {
      const record = result.records[0]
      await router.replace(
        record
          ? { name: 'record', params: { model: current.apiKey, id: record.id } }
          : { name: 'record-new', params: { model: current.apiKey } },
      )

      return
    }

    now.value = new Date()
    records.value = offset === 0 ? result.records : [...records.value, ...result.records]
    linkedTitles.value = { ...linkedTitles.value, ...result.linkedTitles }
    schedules.value = { ...schedules.value, ...result.schedules }
    markedAsInitialData.value = new Set([
      ...markedAsInitialData.value,
      ...(result.initialData ?? []),
    ])
    total.value = result.total
    hasSamples.value = result.hasSamples
    loadState.value = 'ready'

    // Records no longer listed can no longer be chosen.
    const listed = new Set(records.value.map((record) => record.id))
    selected.value = selected.value.filter((id) => listed.has(id))
  } catch {
    if (request === latestLoad) loadState.value = 'failed'
  } finally {
    if (request === latestLoad) loadingMore.value = false
  }
}

/** Shows the whole list again, without waiting for the search's pause. */
function clearSearch(): void {
  query.value = ''
  search.value = ''
}

watch(query, (text) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    search.value = text.trim()
  }, SEARCH_DELAY)
})

// Each model starts with its whole list. Synchronous, so its first load already searches nothing.
watch(
  () => model.value?.id,
  () => {
    query.value = ''
    search.value = ''
    selected.value = []
  },
  { flush: 'sync' },
)

onBeforeUnmount(() => clearTimeout(searchTimer))

// The titles of linked records come with the page, so choosing other relation columns loads it again.
// So do another sort and other filters, which the server applies to the whole list.
watch(
  [
    model,
    () => linkedFields.value.join(),
    search,
    () => formatColumnSort(sort.value),
    () => JSON.stringify(filterInput.value),
  ],
  () => void load(),
  { immediate: true },
)

function recordRoute(record: EditorRecord) {
  return { name: 'record', params: { model: model.value?.apiKey, id: record.id } }
}
</script>

<template>
  <PageColumn v-if="model" class="records" :aria-busy="firstLoad">
    <PageHeader
      :title="schema.menuLabel(model.id, model.label)"
      :description="model.description || undefined"
      docs="records"
    >
      <template v-if="model.kind !== 'singleton'" #actions>
        <AppButton variant="secondary" @click="columnsOpen = true">
          <AppIcon :icon="Columns3" />
          {{ t('panel.listColumns.button') }}
        </AppButton>
        <component
          :is="action.component"
          v-for="action in registries.listActions.all()"
          :key="action.name"
          :model="model"
          :query="listQuery"
          :total="total"
        />
        <component
          :is="recordListMarks()?.component"
          v-if="recordListMarks()"
          :model="model"
          :record-ids="listedIds"
          :mark="setMarks"
        />
        <AppButton
          v-if="session.canContent(model.id, 'create')"
          :disabled="convertingField !== undefined || migrating"
          @click="router.push({ name: 'record-new', params: { model: model.apiKey } })"
        >
          <AppIcon :icon="Plus" />
          {{ t('panel.records.create') }}
        </AppButton>
        <ActionMenu
          v-if="initialData.allowed.value && total > 0"
          :label="t('panel.records.initialData.listMenu')"
          :items="initialDataItems"
          :disabled="listBusy"
          @select="chooseInitialData"
        />
      </template>
    </PageHeader>

    <AppNotice v-if="initialData.progress.value" class="records__notice" tone="accent">
      <span role="status">{{
        t('panel.records.bulk.progress', {
          done: initialData.progress.value.done,
          total: initialData.progress.value.total,
        })
      }}</span>
    </AppNotice>
    <ConfirmDialog
      :open="confirmingInitialData"
      :title="
        t(
          initialDataChoice === 'unmark'
            ? 'panel.records.initialData.unmarkAllTitle'
            : 'panel.records.initialData.markAllTitle',
          { model: model.label },
        )
      "
      :action="
        t(
          initialDataChoice === 'unmark'
            ? 'panel.records.initialData.unmarkAll'
            : 'panel.records.initialData.markAll',
        )
      "
      tone="neutral"
      @update:open="confirmingInitialData = false"
      @confirm="runInitialData(initialDataChoice === 'mark')"
    >
      <p>
        {{
          t(
            initialDataChoice === 'unmark'
              ? 'panel.records.initialData.unmarkAllText'
              : 'panel.records.initialData.markAllText',
          )
        }}
      </p>
    </ConfirmDialog>
    <AppNotice v-if="convertingField" class="records__notice" tone="warning">
      {{
        convertingBlock
          ? t('panel.conversion.recordsNoticeBlock', {
              name: convertingField.label,
              block: convertingBlock.label,
            })
          : t('panel.conversion.recordsNotice', { name: convertingField.label })
      }}
    </AppNotice>
    <AppNotice v-else-if="migrating" class="records__notice" tone="warning">
      {{ t('panel.conversion.migratingNotice') }}
    </AppNotice>
    <div v-if="model.kind !== 'singleton'" class="records__toolbar">
      <div class="records__find">
        <SearchBox
          v-model="query"
          class="records__search"
          :label="t('panel.records.search', { model: model.label })"
          :maxlength="SEARCH_LENGTH"
          :disabled="listBusy"
        />
        <AppButton variant="secondary" :disabled="listBusy" @click="filtersOpen = true">
          <AppIcon :icon="ListFilter" />
          {{ t('panel.records.filters.button') }}
        </AppButton>
      </div>
      <RecordBulkBar
        v-if="(selectedRecords.length > 0 || bulkBusy) && !markingModel"
        v-model:busy="bulkBusy"
        :model="model"
        :records="selectedRecords"
        @clear="selected = []"
        @finished="afterBulk"
      />
    </div>
    <RecordFilterChips
      v-if="model.kind !== 'singleton' && filters.length > 0"
      class="records__filters"
      :model="model"
      :filters="filters"
      @remove="(key) => setFilters(filters.filter((filter) => filter.key !== key))"
      @clear="setFilters([])"
    />
    <p v-if="ordering === 'searching' || ordering === 'filtering'" class="records__hint">
      {{ t(`panel.records.order.${ordering}`) }}
    </p>
    <p v-if="loadState === 'failed'" class="records__message records__message--error" role="alert">
      {{ t('panel.records.loadFailed') }}
    </p>
    <DataTable
      v-else-if="model.kind !== 'singleton'"
      ref="table"
      v-model:selected="selected"
      :columns="tableColumns"
      :rows="rows"
      :row-key="(row) => row.record.id"
      :row-label="(row) => row.title || t('panel.records.untitled')"
      :selectable="selectable"
      :loading="showSkeleton"
      :total="total"
      :loading-more="loadingMore"
      :disabled="listBusy"
      :reorderable="draggable"
      :picked="reorder.picked.value"
      :sort="sort"
      @update:sort="setSort"
      @open="(row) => router.push(recordRoute(row.record))"
      @more="load(records.length)"
    >
      <template #empty>
        <EmptyState
          v-if="loadState === 'ready' && filters.length > 0"
          :icon="FunnelX"
          :title="
            search
              ? t('panel.records.filters.noMatchesSearch', { query: search })
              : t('panel.records.filters.noMatches')
          "
        >
          <template #action>
            <AppButton variant="secondary" @click="setFilters([])">
              {{ t('panel.records.filters.clearFilters') }}
            </AppButton>
          </template>
        </EmptyState>
        <EmptyState
          v-else-if="loadState === 'ready' && search"
          :icon="SearchX"
          :title="t('panel.records.noMatches', { query: search })"
        >
          <template #action>
            <AppButton variant="secondary" @click="clearSearch">
              {{ t('panel.common.clearSearch') }}
            </AppButton>
          </template>
        </EmptyState>
        <EmptyState
          v-else-if="loadState === 'ready'"
          :icon="MODEL_KIND_ICONS[model.kind]"
          :title="t('panel.records.empty')"
        />
      </template>
      <template v-if="draggable" #leading-header>
        <span class="visually-hidden">{{ t('panel.records.order.column') }}</span>
      </template>
      <template v-if="draggable" #leading="{ row }">
        <DragHandle
          :item="row.record.id"
          :name="row.title || t('panel.records.untitled')"
          :picked="reorder.picked.value === row.record.id"
          @keydown="reorder.onKeydown($event, row.record.id)"
          @blur="reorder.onBlur(row.record.id)"
        />
      </template>
      <template v-if="model.previewImageField" #thumbnail="{ row }">
        <RecordPreview :asset="row.preview" />
      </template>
      <template v-if="model.previewImageField" #thumbnail-skeleton>
        <RecordPreview :asset="null" />
      </template>
      <template #skeleton-languages><AppSkeleton width="3.5rem" /></template>
      <template #skeleton-updated><AppSkeleton width="4rem" /></template>
      <template #cell-title="{ row }">
        <span class="records__title">
          <RouterLink class="records__link" :to="recordRoute(row.record)">
            {{ row.title || t('panel.records.untitled') }}
          </RouterLink>
          <AppTooltip v-if="marks[row.record.id]" :text="marks[row.record.id]?.label ?? ''">
            <span class="records__mark">
              <span aria-hidden="true">{{ marks[row.record.id]?.initials }}</span>
              <span class="visually-hidden">{{ marks[row.record.id]?.label }}</span>
            </span>
          </AppTooltip>
          <span v-if="row.record.sample" class="records__badge">
            {{ t('panel.records.sample') }}
          </span>
          <AppTooltip
            v-if="markedAsInitialData.has(row.record.id)"
            v-slot="{ id }"
            :text="t('panel.records.initialData.help')"
          >
            <span tabindex="0" :aria-describedby="id" class="records__badge">
              {{ t('panel.records.initialData.badge') }}
            </span>
          </AppTooltip>
          <AppTooltip
            v-if="row.missing.length > 0"
            :text="t('panel.records.missingLocalesShort', { names: row.missing.join(', ') })"
            align="end"
          >
            <span tabindex="0" class="records__missing">
              <AppIcon :icon="Languages" :size="14" />
              <span class="visually-hidden">{{
                t('panel.records.missingLocalesShort', { names: row.missing.join(', ') })
              }}</span>
            </span>
          </AppTooltip>
        </span>
        <span v-if="phone && builtIn.status" class="records__under-title">
          <RecordListStatus v-bind="statusOf(row.record)" />
        </span>
      </template>
      <template v-for="column in columns" :key="column.id" #[`cell-${column.id}`]="{ row }">
        <RecordListCell :cell="row.cells[column.id] ?? { kind: 'empty' }" />
      </template>
      <template #cell-languages="{ row }">
        <span class="records__locales" aria-hidden="true">
          <span
            v-for="code in row.locales"
            :key="code"
            class="records__locale"
            :class="{ 'records__locale--filled': row.filled.includes(code) }"
            >{{ code }}</span
          >
        </span>
        <span class="visually-hidden">{{
          row.filled.join(', ') || t('panel.records.noValue')
        }}</span>
      </template>
      <template #cell-status="{ row }">
        <RecordListStatus v-bind="statusOf(row.record)" />
      </template>
      <template #cell-updated="{ row }">
        <AppTooltip :text="dates.dateTime(row.record.meta.updatedAt)">
          <time :datetime="row.record.meta.updatedAt">
            {{ dates.relative(row.record.meta.updatedAt, now) }}
          </time>
        </AppTooltip>
      </template>
      <template v-if="draggable" #more>
        <p class="records__hint records__hint--inline">{{ t('panel.records.order.more') }}</p>
      </template>
    </DataTable>
    <p class="visually-hidden" role="status">{{ reorder.announcement.value }}</p>
    <ListColumnsDialog v-model:open="columnsOpen" :model="model" scope="person" />
    <RecordFilterDialog
      v-if="model.kind !== 'singleton'"
      v-model:open="filtersOpen"
      :model="model"
      :filtered="filters.map((filter) => filter.key)"
      :samples="hasSamples"
      @add="(filter) => setFilters(addFilter(filters, filter))"
    />
  </PageColumn>
  <PageColumn v-else>
    <p class="records__message records__message--page">{{ t('panel.models.missing') }}</p>
  </PageColumn>
</template>

<style lang="scss" scoped>
.records {
  padding-bottom: var(--space-l);

  &__notice {
    margin: 0 0 var(--space-m);
  }

  &__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
    margin-bottom: var(--space-m);
  }

  &__find {
    display: flex;
    flex: 0 1 28rem;
    gap: var(--space-s);
    align-items: center;
    min-width: min(100%, 14rem);
  }

  &__search {
    flex: 1 1 auto;
  }

  &__hint {
    margin: 0 0 var(--space-m);
    font-size: var(--text-xs);
    color: var(--color-muted);

    // Beside Show more.
    &--inline {
      margin: 0;
    }
  }

  &__filters {
    margin: 0 0 var(--space-m);
  }

  &__message {
    margin: 0;
    color: var(--color-muted);

    &--error {
      color: var(--color-danger);
    }

    &--page {
      padding-top: var(--space-l);
    }
  }

  &__title {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-width: 0;

    &:has(+ .records__under-title) {
      margin-top: var(--space-2xs);
    }
  }

  &__badge {
    flex: none;
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 5px;
  }

  &__mark {
    display: inline-grid;
    flex: none;
    place-items: center;
    width: 1.375rem;
    height: 1.375rem;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-on-accent);
    background: var(--color-accent);
    border-radius: 50%;
  }

  &__missing {
    display: inline-flex;
    flex: none;
    color: var(--color-warning);
  }

  &__link {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    font-weight: 500;
    color: var(--color-text);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  &__locales {
    display: inline-flex;
    gap: 3px;
  }

  // On a phone, under the title, where the status column would be out of view.
  &__under-title {
    display: flex;
    margin-block: var(--space-2xs);
  }

  &__locale {
    padding: 0 var(--space-2xs);
    font-size: var(--text-2xs);
    font-weight: 500;
    color: var(--color-faint);
    text-transform: uppercase;
    border: 1px solid var(--color-border);
    border-radius: 4px;
    opacity: 0.7;

    &--filled {
      color: var(--color-text);
      border-color: var(--color-border-strong);
      opacity: 1;
    }
  }
}
</style>
