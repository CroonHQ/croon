<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { previewOf, rememberPreviews } from '../content/recordPreviews'
import { recordTitle } from '../content/recordTitle'
import type { EditorRecord } from '../content/types'
import type { Asset } from '../media/types'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import RecordPreview from './RecordPreview.vue'
import SearchBox from './SearchBox.vue'

/**
 * Chooses existing records for a relation field: one model at a time (a
 * switch above the list when the field allows several), searched by title
 * on the server as the person types, 20 records at a time with "Load more".
 * Records already linked (`exclude`) are left out; each shows its preview
 * image when its model has one. With `multiple`, records
 * are ticked and linked together; otherwise choosing one links it at once.
 * Every control is a native button or checkbox, so the dialog works from
 * the keyboard.
 */
const props = defineProps<{
  models: readonly Model[]
  exclude: readonly string[]
  multiple: boolean
  /** The relation field's name, in the title. */
  fieldLabel: string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ pick: [records: EditorRecord[]] }>()

const PAGE = 20
/** How long typing pauses before searching, in milliseconds. */
const SEARCH_DELAY = 250

const { t } = useI18n()
const schema = useSchema()
const dates = useDateFormat()

const modelId = ref('')
const query = ref('')
const results = ref<EditorRecord[]>([])
const total = ref(0)
const loading = ref(false)
const failed = ref(false)
/** Ticked records, in the order they were ticked. */
const chosen = ref<EditorRecord[]>([])
let latestSearch = 0
let timer: ReturnType<typeof setTimeout> | undefined
/** Set while opening resets the search, so the reset does not search again. */
let resetting = false
const list = useTemplateRef('list')

const model = computed(() => props.models.find((item) => item.id === modelId.value))
const modelOptions = computed(() =>
  props.models.map((item) => ({ value: item.id, label: item.label })),
)
const shown = computed(() => results.value.filter((record) => !props.exclude.includes(record.id)))
const primaryLocale = computed(() => schema.localeCodes.value[0] ?? 'en')
const more = computed(() => !failed.value && results.value.length < total.value)

watch(open, (isOpen) => {
  clearTimeout(timer)

  if (!isOpen) return

  resetting = true
  chosen.value = []
  query.value = ''
  modelId.value = props.models[0]?.id ?? ''
  resetting = false
  void search(false)
})

// Synchronous, so the reset on opening is told apart from a change.
watch(
  modelId,
  () => {
    if (!resetting) void search(false)
  },
  { flush: 'sync' },
)

watch(
  query,
  () => {
    clearTimeout(timer)

    if (!resetting) timer = setTimeout(() => void search(false), SEARCH_DELAY)
  },
  { flush: 'sync' },
)

/** Reads the first page of matches, or the next one with `more`; only the latest search shows. */
async function search(more: boolean): Promise<void> {
  if (!model.value) return

  const current = ++latestSearch

  loading.value = true
  failed.value = false

  try {
    const page = await operation<{
      records: EditorRecord[]
      total: number
      previews?: Record<string, Asset | null>
    }>('records.list', {
      modelId: model.value.id,
      limit: PAGE,
      offset: more ? results.value.length : 0,
      ...(query.value.trim() === '' ? {} : { search: query.value.trim() }),
    })

    if (current !== latestSearch) return

    rememberPreviews(page.previews)
    results.value = more ? [...results.value, ...page.records] : page.records
    total.value = page.total
  } catch {
    if (current === latestSearch) failed.value = true
  } finally {
    if (current === latestSearch) loading.value = false
  }
}

/**
 * Reads the next page. Once it was the last, "Load more" goes, so focus
 * moves to the first record it brought rather than leaving the dialog.
 */
async function loadMore(): Promise<void> {
  const before = shown.value.length

  await search(true)

  if (more.value) return

  await nextTick()
  list.value?.querySelectorAll<HTMLElement>('input, button')[before]?.focus()
}

function title(record: EditorRecord): string {
  return (
    (model.value && recordTitle(record, model.value, primaryLocale.value)) ||
    t('panel.records.untitled')
  )
}

function isChosen(record: EditorRecord): boolean {
  return chosen.value.some((item) => item.id === record.id)
}

function toggle(record: EditorRecord, checked: boolean): void {
  chosen.value = checked
    ? [...chosen.value, record]
    : chosen.value.filter((item) => item.id !== record.id)
}

function pick(records: EditorRecord[]): void {
  if (records.length === 0) return

  emit('pick', records)
  open.value = false
}
</script>

<template>
  <AppDialog v-model:open="open" :title="t('panel.relations.chooseTitle', { name: fieldLabel })">
    <div class="record-picker">
      <SegmentedControl
        v-if="models.length > 1"
        v-model="modelId"
        name="record-picker-model"
        :label="t('panel.relations.model')"
        :options="modelOptions"
      />
      <SearchBox
        v-model="query"
        :label="t('panel.relations.search', { model: model?.label ?? '' })"
        aria-controls="record-picker-results"
      />

      <div id="record-picker-results" class="record-picker__results" :aria-busy="loading">
        <p v-if="failed" class="record-picker__empty" role="alert">
          {{ t('panel.records.loadFailed') }}
        </p>
        <ul v-else-if="shown.length > 0" ref="list" class="record-picker__list" role="list">
          <li v-for="record in shown" :key="record.id">
            <label v-if="multiple" class="record-picker__item">
              <input
                type="checkbox"
                class="record-picker__check"
                :checked="isChosen(record)"
                @change="toggle(record, ($event.target as HTMLInputElement).checked)"
              />
              <RecordPreview v-if="model?.previewImageField" :asset="previewOf(record.id)" />
              <span class="record-picker__title">{{ title(record) }}</span>
              <StatusBadge :status="record.status" :publish-on-save="model?.publishOnSave" short />
              <span class="record-picker__date">{{ dates.dateTime(record.meta.updatedAt) }}</span>
            </label>
            <button v-else type="button" class="record-picker__item" @click="pick([record])">
              <RecordPreview v-if="model?.previewImageField" :asset="previewOf(record.id)" />
              <span class="record-picker__title">{{ title(record) }}</span>
              <StatusBadge :status="record.status" :publish-on-save="model?.publishOnSave" short />
              <span class="record-picker__date">{{ dates.dateTime(record.meta.updatedAt) }}</span>
            </button>
          </li>
        </ul>
        <p v-else-if="!loading && !more" class="record-picker__empty">
          {{
            results.length > 0
              ? t('panel.relations.allLinked')
              : query.trim() === ''
                ? t('panel.relations.noRecords')
                : t('panel.relations.noMatches', { query: query.trim() })
          }}
        </p>
        <AppButton
          v-if="more"
          class="record-picker__more"
          variant="ghost"
          :busy="loading"
          @click="loadMore"
        >
          {{ t('panel.relations.loadMore', { n: total - results.length }) }}
        </AppButton>
      </div>
      <p class="visually-hidden" role="status">
        {{ loading ? '' : t('panel.relations.found', total) }}
      </p>

      <footer class="record-picker__actions">
        <AppButton variant="secondary" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton v-if="multiple" :disabled="chosen.length === 0" @click="pick(chosen)">
          {{ t('panel.relations.link', chosen.length) }}
        </AppButton>
      </footer>
    </div>
  </AppDialog>
</template>

<style lang="scss" scoped>
.record-picker {
  display: grid;
  gap: var(--space-s);

  // A steady height, so the dialog does not jump while results change.
  &__results {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
    gap: var(--space-2xs);
    height: min(22rem, 46vh);
    overflow-y: auto;
  }

  // One column as wide as the dialog, so a long title shortens instead of pushing the date out.
  &__list {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    margin: 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid var(--color-border);

    > li {
      border-bottom: 1px solid var(--color-border);
    }
  }

  // Flexible, since a preview image adds a part to some models' rows.
  &__item {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    width: 100%;
    min-height: var(--control-height);
    padding: var(--space-2xs) 0;
    font: inherit;
    font-size: var(--text-s);
    color: inherit;
    text-align: left;
    background: none;
    border: 0;
    cursor: pointer;

    &:hover {
      background: var(--color-hover);
    }

    &:focus-visible,
    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: -2px;
    }
  }

  &__check {
    margin: 0;
  }

  &__check:focus-visible {
    outline: none;
  }

  &__title {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  // On a phone the title needs the room.
  &__date {
    flex: none;
    font-size: var(--text-xs);
    color: var(--color-faint);
    white-space: nowrap;

    @media (width < 40rem) {
      display: none;
    }
  }

  &__empty {
    margin: 0;
    padding: var(--space-s);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__more {
    justify-self: start;
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
