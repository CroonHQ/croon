<script setup lang="ts">
import { CircleCheck, KeyRound, Send } from '@lucide/vue'
import { computed, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { avatarColor, initials } from '../../shared/format'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import {
  publishInBatches,
  publishProblems,
  tally,
  type PendingPage,
  type PendingRecord,
  type PublishResult,
} from '../pending/pending'
import ScheduledChanges from '../pending/ScheduledChanges.vue'
import { usePendingCount } from '../pending/usePendingCount'
import { useDateFormat } from '../preferences/usePreferences'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { actorName } from '../users/users'

/**
 * Every record with changes the site does not show yet, in the models the
 * person may publish (`records.pending`), most recently changed first: its
 * title, model, whether it is new, unpublished, or changed, and who changed
 * it last and when. People tick the records they reviewed (or Select all) and Publish:
 * the records go to `records.publishMany` a batch at a time, one request
 * after another, with the progress shown. Records that cannot be published
 * stay listed with what they need, and the rest leave the list. A model
 * filter shows one model's records alone. Below, the publications and
 * unpublications planned in those models (`ScheduledChanges`).
 */
const PAGE_SIZE = 50
const SKELETON_ROWS = 5

const { t } = useI18n()
const schema = useSchema()
const dates = useDateFormat()
const toasts = useToasts()
const pendingCount = usePendingCount()

const records = shallowRef<PendingRecord[]>([])
const total = ref(0)
const models = shallowRef<PendingPage['models']>([])
const modelFilter = ref('')
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const loadingMore = ref(false)
const showSkeleton = useDelayedFlag(
  computed(() => loadState.value === 'loading' && !loadingMore.value),
)
const selected = ref(new Set<string>())
/** Why records could not be published, by ID, kept while they stay listed. */
const refusals = ref(new Map<string, PublishResult>())
const progress = ref<{ done: number; total: number } | null>(null)
/** "Now" for relative times, refreshed with each load. */
const now = ref(new Date())

const languageNames = computed(
  () => new Map((schema.schema.value?.locales ?? []).map((item) => [item.code, item.name])),
)

const rows = computed(() =>
  records.value.map((record) => {
    const model = schema.modelById(record.modelId)
    const editor = record.updatedBy ? actorName(record.updatedBy, t) : t('panel.dashboard.apiToken')

    return {
      record,
      modelLabel: model?.label ?? record.model,
      editor,
      problem: problemText(refusals.value.get(record.id), record.modelId),
    }
  }),
)
const filterOptions = computed(() =>
  models.value.map((entry) => ({
    id: entry.id,
    label: `${schema.modelById(entry.id)?.label ?? entry.id} (${entry.pending})`,
  })),
)
const allSelected = computed(
  () => rows.value.length > 0 && rows.value.every((row) => selected.value.has(row.record.id)),
)
const someSelected = computed(() => selected.value.size > 0 && !allSelected.value)
const publishing = computed(() => progress.value !== null)

/** What a refused record needs, as one line. */
function problemText(result: PublishResult | undefined, modelId: string): string | null {
  if (!result || result.status === 'published') return null
  if (result.status === 'converting') return t('panel.pending.converting')
  if (result.status === 'changed') return t('panel.pending.changed')
  if (result.status !== 'invalid') return t('panel.pending.notFound')

  const { fields, locales } = publishProblems(result.errors, schema.modelById(modelId))
  const parts = []

  if (fields.length > 0) parts.push(t('panel.pending.missingFields', { names: fields.join(', ') }))
  if (locales.length > 0) {
    parts.push(
      t('panel.pending.missingLocales', {
        names: locales.map((code) => languageNames.value.get(code) ?? code).join(', '),
      }),
    )
  }

  return parts.join(' ') || t('panel.pending.needsFixes')
}

/** Only the latest load may update the list: earlier replies arrive too late. */
let latestLoad = 0

async function load(offset = 0): Promise<void> {
  const request = ++latestLoad

  loadState.value = 'loading'
  loadingMore.value = offset > 0

  try {
    const result = await operation<PendingPage>('records.pending', {
      limit: PAGE_SIZE,
      offset,
      ...(modelFilter.value ? { modelId: modelFilter.value } : {}),
    })

    if (request !== latestLoad) return

    now.value = new Date()
    records.value = offset === 0 ? result.records : [...records.value, ...result.records]
    total.value = result.total
    models.value = result.models
    loadState.value = 'ready'

    // Records no longer listed can no longer be chosen.
    const listed = new Set(records.value.map((record) => record.id))
    selected.value = new Set([...selected.value].filter((id) => listed.has(id)))
  } catch {
    if (request === latestLoad) loadState.value = 'failed'
  } finally {
    if (request === latestLoad) loadingMore.value = false
  }
}

watch(modelFilter, () => void load(), { immediate: true })

function toggle(id: string, checked: boolean): void {
  const next = new Set(selected.value)

  if (checked) next.add(id)
  else next.delete(id)

  selected.value = next
}

function toggleAll(checked: boolean): void {
  selected.value = checked ? new Set(rows.value.map((row) => row.record.id)) : new Set()
}

async function publish(): Promise<void> {
  const ids = records.value.map((record) => record.id).filter((id) => selected.value.has(id))

  if (ids.length === 0) return

  const { results, failed } = await publishInBatches(
    ids,
    async (batch) =>
      (await operation<{ results: PublishResult[] }>('records.publishMany', { ids: batch }))
        .results,
    (done, count) => {
      progress.value = { done, total: count }
    },
  )
  const next = new Map(refusals.value)

  for (const result of results) {
    if (result.status === 'published') next.delete(result.id)
    else next.set(result.id, result)
  }

  refusals.value = next
  selected.value = new Set()
  progress.value = null

  const { published, invalid, skipped } = tally(results)
  const parts = [t('panel.pending.publishedCount', { n: published }, published)]

  if (invalid > 0) parts.push(t('panel.pending.refusedCount', { n: invalid }, invalid))
  if (skipped > 0) parts.push(t('panel.pending.skippedCount', { n: skipped }, skipped))

  // Error only when nothing went out; a partial result is a warning.
  const tone = published === 0 ? 'error' : failed || parts.length > 1 ? 'warning' : 'success'

  toasts.show(
    failed ? t('panel.pending.stopped', { n: published }, published) : parts.join(', '),
    tone,
  )

  await Promise.all([load(), pendingCount.refresh()])
}
</script>

<template>
  <PageColumn class="pending" :aria-busy="loadState === 'loading' && !loadingMore">
    <PageHeader
      :title="t('panel.pending.title')"
      :description="t('panel.pending.description')"
      docs="pending"
    >
      <template #actions>
        <label v-if="filterOptions.length > 1 || modelFilter" class="pending__filter">
          <span class="visually-hidden">{{ t('panel.pending.model') }}</span>
          <select v-model="modelFilter" :disabled="publishing">
            <option value="">{{ t('panel.pending.allModels') }}</option>
            <option v-for="option in filterOptions" :key="option.id" :value="option.id">
              {{ option.label }}
            </option>
          </select>
        </label>
        <AppButton :disabled="selected.size === 0" :busy="publishing" @click="publish">
          <AppIcon :icon="Send" />
          {{
            selected.size > 0
              ? t('panel.pending.publishSelected', { n: selected.size }, selected.size)
              : t('panel.pending.publish')
          }}
        </AppButton>
      </template>
    </PageHeader>

    <p class="pending__progress" role="status">
      <template v-if="progress">
        {{ t('panel.pending.progress', { done: progress.done, total: progress.total }) }}
      </template>
    </p>

    <p v-if="loadState === 'failed'" class="pending__message pending__message--error" role="alert">
      {{ t('panel.pending.loadFailed') }}
    </p>
    <EmptyState
      v-else-if="loadState === 'ready' && records.length === 0"
      :icon="CircleCheck"
      :title="t('panel.pending.empty')"
      :text="t('panel.pending.emptyText')"
    />
    <div v-else-if="records.length > 0 || showSkeleton" class="pending__table-wrapper">
      <table class="pending__table">
        <thead>
          <tr>
            <th scope="col" class="pending__check-cell">
              <input
                type="checkbox"
                :checked="allSelected"
                :indeterminate="someSelected"
                :disabled="publishing || records.length === 0"
                :aria-label="t('panel.pending.selectAll', { n: rows.length }, rows.length)"
                @change="toggleAll(($event.target as HTMLInputElement).checked)"
              />
            </th>
            <th scope="col">{{ t('panel.records.title') }}</th>
            <th scope="col">{{ t('panel.pending.model') }}</th>
            <th scope="col">{{ t('panel.records.status') }}</th>
            <th scope="col">{{ t('panel.pending.lastChange') }}</th>
          </tr>
        </thead>
        <tbody v-if="records.length === 0">
          <tr v-for="row in SKELETON_ROWS" :key="row">
            <td class="pending__check-cell" />
            <td><AppSkeleton :width="`${40 + ((row * 17) % 45)}%`" /></td>
            <td><AppSkeleton width="5rem" /></td>
            <td><AppSkeleton width="4rem" /></td>
            <td><AppSkeleton width="7rem" /></td>
          </tr>
        </tbody>
        <tbody v-else>
          <tr
            v-for="row in rows"
            :key="row.record.id"
            class="pending__row"
            :class="{ 'pending__row--refused': row.problem }"
          >
            <td class="pending__check-cell">
              <input
                type="checkbox"
                :checked="selected.has(row.record.id)"
                :disabled="publishing"
                :aria-label="
                  t('panel.pending.select', {
                    title: row.record.title || t('panel.records.untitled'),
                  })
                "
                @change="toggle(row.record.id, ($event.target as HTMLInputElement).checked)"
              />
            </td>
            <td class="pending__title-cell">
              <RouterLink
                class="pending__link"
                :to="{ name: 'record', params: { model: row.record.model, id: row.record.id } }"
              >
                {{ row.record.title || t('panel.records.untitled') }}
              </RouterLink>
              <span v-if="row.problem" class="pending__problem">{{ row.problem }}</span>
            </td>
            <td>{{ row.modelLabel }}</td>
            <td>
              <StatusBadge :status="row.record.status" short new-draft />
            </td>
            <td>
              <span class="pending__change">
                <span v-if="row.record.updatedBy" class="pending__editor">
                  <span
                    class="pending__avatar"
                    :style="
                      row.record.updatedBy.type === 'token'
                        ? undefined
                        : { background: avatarColor(row.editor) }
                    "
                    aria-hidden="true"
                  >
                    <AppIcon
                      v-if="row.record.updatedBy.type === 'token'"
                      :icon="KeyRound"
                      :size="10"
                    />
                    <template v-else>{{ initials(row.editor) }}</template>
                  </span>
                  {{ row.editor }}
                </span>
                <AppTooltip :text="dates.dateTime(row.record.updatedAt)">
                  <time :datetime="row.record.updatedAt">
                    {{ dates.relative(row.record.updatedAt, now) }}
                  </time>
                </AppTooltip>
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="loadState !== 'failed' && records.length < total" class="pending__more">
      <AppButton
        variant="secondary"
        :busy="loadingMore"
        :disabled="publishing"
        @click="load(records.length)"
      >
        {{ t('panel.records.more', { count: total - records.length }) }}
      </AppButton>
    </div>

    <ScheduledChanges />
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';
@use '../../styles/controls' as *;

.pending {
  padding-bottom: var(--space-l);

  &__filter select {
    @include text-control;
    @include select-chevron;

    width: auto;
  }

  &__progress {
    margin: 0 0 var(--space-s);
    font-size: var(--text-s);
    color: var(--color-muted);

    &:empty {
      display: none;
    }
  }

  &__message {
    margin: 0;
    color: var(--color-muted);

    &--error {
      color: var(--color-danger);
    }
  }

  &__table-wrapper {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;
  }

  &__row:hover td {
    background: var(--color-hover);
  }

  &__check-cell {
    width: 1%;

    input {
      vertical-align: middle;
    }
  }

  &__title-cell {
    max-width: 24rem;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  &__link {
    font-weight: 500;
    color: var(--color-text);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  &__problem {
    display: block;
    font-size: var(--text-xs);
    color: var(--color-danger);
    white-space: normal;
  }

  &__change {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
  }

  &__editor {
    display: inline-flex;
    gap: 0.3125rem;
    align-items: center;
    color: var(--color-text);
  }

  &__avatar {
    display: inline-grid;
    flex: none;
    place-items: center;
    width: 1rem;
    height: 1rem;
    font-size: 0.5625rem;
    font-weight: 600;
    color: #fff;
    background: var(--color-muted);
    border-radius: 50%;
  }

  &__more {
    padding-top: var(--space-m);
  }
}
</style>
