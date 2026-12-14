<script setup lang="ts">
import { ChevronRight, KeyRound, NotebookPen, Pencil, Plus, TriangleAlert } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { avatarColor, initials } from '../../shared/format'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import MarkdownInput from '../components/MarkdownInput.vue'
import PageColumn from '../components/PageColumn.vue'
import WeeklyChart from '../components/WeeklyChart.vue'
import {
  firstName,
  partOfDay,
  quickCreate,
  statusShares,
  type Dashboard,
  type RecordCounts,
} from '../content/dashboard'
import { fetchHealth, type Health } from '../health'
import { useDateFormat } from '../preferences/usePreferences'
import { renderMarkdown } from '../project/note'
import { useProject } from '../project/useProject'
import { publishedSamples, shouldWarnAboutSamples, type SampleList } from '../samples/samples'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { ToolbarOption } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { actorName } from '../users/users'

/**
 * The panel's home page. A greeting for the hour in the person's time zone,
 * the project, the server's state, and New record buttons for the
 * collections written most; the project's note to its team (Markdown,
 * edited here by admins and developers); then an overview of the content
 * the person may read (`dashboard.get`): a card per collection with its
 * records by status, or a singleton's status; the latest edits; and
 * records created and published per week. The page's heading names the
 * screen for screen readers; the greeting is what people see. A recent
 * edit's link is named by the record's title alone, its status, model,
 * editor, and time describing it, so lists of links stay short to hear.
 * People who manage the schema are warned when sample records left over
 * from development are published outside it (`samples.list`); a failed
 * call shows nothing.
 */
const NOTE_TOOLBAR: ToolbarOption[] = [
  'bold',
  'italic',
  'link',
  'heading2',
  'heading3',
  'bulletList',
  'numberedList',
  'blockquote',
]
const NOTE_MAX_LENGTH = 10_000
const STATUSES = ['published', 'changed', 'draft'] as const

const { t, n } = useI18n()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const project = useProject()
const toasts = useToasts()
const dates = useDateFormat()
const { message: noteError, capture: captureNoteError, clear: clearNoteError } = useFormErrors()
const health = ref<Health | null>(null)
const failed = ref(false)
const overview = shallowRef<Dashboard | null>(null)
const overviewState = ref<'loading' | 'ready' | 'failed'>('loading')
const controller = new AbortController()
/** "Now" for the greeting and relative times, set again when the overview arrives. */
const now = ref(new Date())

const status = computed(() => {
  if (health.value) return 'ok'
  return failed.value ? 'error' : 'loading'
})
const showSkeleton = useDelayedFlag(computed(() => status.value === 'loading'))
const showOverviewSkeleton = useDelayedFlag(computed(() => overviewState.value === 'loading'))
const canReadContent = computed(() => session.can('content.manage'))
const sampleList = ref<SampleList | null>(null)
const publishedSampleCount = computed(() =>
  sampleList.value && shouldWarnAboutSamples(sampleList.value)
    ? publishedSamples(sampleList.value)
    : 0,
)

const greeting = computed(() =>
  t(`panel.dashboard.greeting.${partOfDay(now.value, dates.display.value.timeZone)}`, {
    name: firstName(session.actor.value?.name ?? ''),
  }),
)
const shortcuts = computed(() =>
  quickCreate(
    (overview.value?.models ?? []).filter((model) => session.canContent(model.id, 'create')),
  ),
)

/** "1 published · 0 changed · 2 drafts", each count in its plural form. */
function statusCounts(records: RecordCounts): string {
  return STATUSES.map((name) => t(`panel.dashboard.statusCounts.${name}`, records[name])).join(
    ' · ',
  )
}

const recent = computed(() =>
  (overview.value?.recent ?? []).map((edit) => {
    const model = schema.modelById(edit.modelId)

    return {
      ...edit,
      model,
      title: edit.title || t('panel.records.untitled'),
      editor: edit.updatedBy ? actorName(edit.updatedBy, t) : t('panel.dashboard.apiToken'),
    }
  }),
)

/** The chart's two series: records created and records published. */
const chartSeries = computed(() => [
  {
    label: t('panel.dashboard.createdColumn'),
    count: (value: number) => t('panel.dashboard.createdCount', value),
  },
  {
    label: t('panel.dashboard.publishedColumn'),
    count: (value: number) => t('panel.dashboard.publishedCount', value),
  },
])
const chartWeeks = computed(() =>
  (overview.value?.weeks ?? []).map((week) => ({
    start: week.start,
    counts: [week.created, week.published],
  })),
)

function chartSummary([created, published]: readonly string[]): string {
  return t('panel.dashboard.chartSummary', { created, published })
}

const canEditNote = computed(() => session.can('project.note'))
const noteHtml = computed(() => renderMarkdown(project.note.value ?? ''))
const editingNote = ref(false)
const noteDraft = ref<unknown>(null)
const savingNote = ref(false)

function editNote(): void {
  clearNoteError()
  noteDraft.value = project.note.value || null
  editingNote.value = true
}

async function saveNote(): Promise<void> {
  savingNote.value = true
  clearNoteError()

  try {
    await project.updateNote(typeof noteDraft.value === 'string' ? noteDraft.value : '')
    editingNote.value = false
    toasts.show(t('panel.toasts.noteSaved'))
  } catch (error) {
    captureNoteError(error)
  } finally {
    savingNote.value = false
  }
}

async function loadOverview(): Promise<void> {
  if (!canReadContent.value) return

  try {
    overview.value = await operation<Dashboard>('dashboard.get')
    now.value = new Date()
    overviewState.value = 'ready'
  } catch {
    overviewState.value = 'failed'
  }
}

async function loadSamples(): Promise<void> {
  if (!session.can('schema.manage')) return

  try {
    sampleList.value = await operation<SampleList>('samples.list')
  } catch {
    sampleList.value = null
  }
}

onMounted(async () => {
  void loadOverview()
  void loadSamples()
  void project.load().catch(() => undefined)

  try {
    health.value = await fetchHealth(controller.signal)
  } catch {
    failed.value = !controller.signal.aborted
  }
})

onBeforeUnmount(() => controller.abort())
</script>

<template>
  <PageColumn class="dashboard" :aria-busy="overviewState === 'loading'">
    <header class="dashboard__welcome">
      <h1 class="visually-hidden">{{ t('panel.dashboard.title') }}</h1>
      <div class="dashboard__hello">
        <p class="dashboard__greeting">{{ greeting }}</p>
        <p class="dashboard__intro">
          {{ t('panel.dashboard.intro', { project: project.brand.value.name }) }}
        </p>
      </div>
      <p class="dashboard__status" :data-status="status" aria-live="polite">
        <template v-if="health">{{
          overview?.pro
            ? t('panel.dashboard.connectedPro', { version: health.version, pro: overview.pro })
            : t('panel.dashboard.connected', { version: health.version })
        }}</template>
        <template v-else-if="failed">{{ t('panel.dashboard.unreachable') }}</template>
        <template v-else-if="showSkeleton">
          <AppSkeleton width="10rem" />
          <span class="visually-hidden">{{ t('panel.dashboard.connecting') }}</span>
        </template>
      </p>
      <div
        v-if="shortcuts.length"
        class="dashboard__shortcuts"
        role="group"
        aria-labelledby="dashboard-new"
      >
        <span id="dashboard-new" class="dashboard__shortcuts-label">{{
          t('panel.dashboard.newRecordIn')
        }}</span>
        <AppButton
          v-for="model in shortcuts"
          :key="model.id"
          class="dashboard__shortcut"
          variant="secondary"
          @click="router.push({ name: 'record-new', params: { model: model.apiKey } })"
        >
          <AppIcon :icon="Plus" :size="14" />
          {{ model.label }}
        </AppButton>
      </div>
    </header>

    <AppNotice v-if="publishedSampleCount > 0" tone="warning" :icon="TriangleAlert">
      {{
        t(
          'panel.dashboard.samplesPublished',
          { count: n(publishedSampleCount) },
          publishedSampleCount,
        )
      }}
      <template #actions>
        <RouterLink :to="{ name: 'samples' }">{{ t('panel.dashboard.samplesReview') }}</RouterLink>
      </template>
    </AppNotice>

    <section
      v-if="project.note.value || (canEditNote && project.note.value !== null)"
      class="dashboard__card dashboard__note"
      aria-labelledby="dashboard-note"
    >
      <!-- People who only read the note see the note alone: the heading is for those who write it. -->
      <header v-if="canEditNote" class="dashboard__card-header">
        <span class="dashboard__tile"><AppIcon :icon="NotebookPen" /></span>
        <h2 id="dashboard-note" class="dashboard__title">{{ t('panel.dashboard.note') }}</h2>
        <AppButton
          v-if="!editingNote"
          class="dashboard__header-action"
          variant="ghost"
          @click="editNote"
        >
          <AppIcon :icon="Pencil" :size="14" />
          {{ t(project.note.value ? 'panel.dashboard.editNote' : 'panel.dashboard.addNote') }}
        </AppButton>
      </header>
      <h2 v-else id="dashboard-note" class="visually-hidden">{{ t('panel.dashboard.note') }}</h2>
      <form v-if="editingNote" class="dashboard__note-form" novalidate @submit.prevent="saveNote">
        <p v-if="noteError" class="dashboard__message" role="alert">{{ noteError }}</p>
        <label class="visually-hidden" for="dashboard-note-text">{{
          t('panel.dashboard.note')
        }}</label>
        <MarkdownInput
          id="dashboard-note-text"
          v-model="noteDraft"
          :label="t('panel.dashboard.note')"
          :toolbar="NOTE_TOOLBAR"
          :maxlength="NOTE_MAX_LENGTH"
          :placeholder="t('panel.dashboard.notePlaceholder')"
        />
        <footer class="dashboard__note-actions">
          <AppButton variant="secondary" @click="editingNote = false">{{
            t('panel.common.cancel')
          }}</AppButton>
          <AppButton type="submit" :busy="savingNote">{{ t('panel.common.save') }}</AppButton>
        </footer>
      </form>
      <!-- eslint-disable-next-line vue/no-v-html -- renderMarkdown sanitizes it with DOMPurify. -->
      <div v-else-if="project.note.value" class="dashboard__note-body" v-html="noteHtml" />
      <p v-else class="dashboard__muted">{{ t('panel.dashboard.noNote') }}</p>
    </section>

    <p v-if="overviewState === 'failed'" class="dashboard__message" role="alert">
      {{ t('panel.dashboard.loadFailed') }}
    </p>

    <section v-if="canReadContent" class="dashboard__content" aria-labelledby="dashboard-content">
      <h2 id="dashboard-content" class="dashboard__section-title">
        {{ t('panel.dashboard.content') }}
      </h2>
      <ul v-if="overview" class="dashboard__models">
        <li v-for="model in overview.models" :key="model.id">
          <RouterLink
            class="dashboard__card dashboard__model"
            :to="
              model.record
                ? { name: 'record', params: { model: model.apiKey, id: model.record.id } }
                : { name: 'records', params: { model: model.apiKey } }
            "
          >
            <span class="dashboard__card-header">
              <span class="dashboard__tile"><AppIcon :icon="MODEL_KIND_ICONS[model.kind]" /></span>
              <span class="dashboard__title">{{ model.label }}</span>
              <AppIcon class="dashboard__chevron" :icon="ChevronRight" :size="14" />
            </span>
            <template v-if="model.kind === 'singleton'">
              <span class="dashboard__singleton">
                <StatusBadge
                  v-if="model.record"
                  :status="model.record.status"
                  :publish-on-save="schema.modelById(model.id)?.publishOnSave"
                />
                <span v-else class="dashboard__muted">{{ t('panel.dashboard.notStarted') }}</span>
              </span>
              <span class="dashboard__open">{{
                t(model.record ? 'panel.dashboard.editRecord' : 'panel.dashboard.startRecord')
              }}</span>
            </template>
            <template v-else>
              <span class="dashboard__count">
                <strong class="dashboard__number">{{ model.records.total }}</strong>
                {{ t('panel.dashboard.records', model.records.total) }}
              </span>
              <span class="dashboard__shares" aria-hidden="true">
                <template v-for="(share, name) in statusShares(model.records)" :key="name">
                  <span
                    v-if="share > 0"
                    class="dashboard__share"
                    :class="`dashboard__share--${name}`"
                    :style="{ flexGrow: share }"
                  />
                </template>
              </span>
              <span class="visually-hidden">{{ statusCounts(model.records) }}</span>
              <span class="dashboard__legend" aria-hidden="true">
                <span
                  v-for="name in STATUSES"
                  :key="name"
                  class="dashboard__legend-item"
                  :class="[
                    `dashboard__legend-item--${name}`,
                    { 'dashboard__legend-item--none': model.records[name] === 0 },
                  ]"
                  >{{ t(`panel.dashboard.statusCounts.${name}`, model.records[name]) }}</span
                >
              </span>
            </template>
          </RouterLink>
        </li>
      </ul>
      <ul v-else-if="showOverviewSkeleton" class="dashboard__models">
        <li v-for="row in 3" :key="row" class="dashboard__card dashboard__model">
          <AppSkeleton width="50%" />
          <AppSkeleton width="30%" height="1.75rem" />
          <AppSkeleton height="0.375rem" />
        </li>
      </ul>
    </section>

    <div v-if="overview" class="dashboard__activity">
      <section class="dashboard__card dashboard__recent" aria-labelledby="dashboard-recent">
        <header class="dashboard__card-header">
          <h2 id="dashboard-recent" class="dashboard__title">{{ t('panel.dashboard.recent') }}</h2>
        </header>
        <p v-if="recent.length === 0" class="dashboard__empty">
          {{ t('panel.dashboard.noRecent') }}
        </p>
        <ol v-else class="dashboard__rows">
          <li v-for="edit in recent" :key="edit.record.id">
            <RouterLink
              class="dashboard__row"
              :to="{ name: 'record', params: { model: edit.record.model, id: edit.record.id } }"
              :aria-label="edit.title"
              :aria-describedby="`recent-${edit.record.id}-status recent-${edit.record.id}-meta recent-${edit.record.id}-time`"
            >
              <span class="dashboard__tile dashboard__tile--small"
                ><AppIcon :icon="MODEL_KIND_ICONS[edit.model?.kind ?? 'collection']" :size="14"
              /></span>
              <span class="dashboard__row-main">
                <span class="dashboard__row-title">
                  <span class="dashboard__row-name">{{ edit.title }}</span>
                  <StatusBadge
                    :id="`recent-${edit.record.id}-status`"
                    :status="edit.record.status"
                    :publish-on-save="edit.model?.publishOnSave"
                    short
                  />
                </span>
                <span :id="`recent-${edit.record.id}-meta`" class="dashboard__row-meta">
                  <span class="dashboard__row-model">{{
                    edit.model?.label ?? edit.record.model
                  }}</span>
                  <span v-if="edit.updatedBy" class="dashboard__editor">
                    <span
                      class="dashboard__avatar"
                      :style="
                        edit.updatedBy.type === 'token'
                          ? undefined
                          : { background: avatarColor(edit.editor) }
                      "
                      aria-hidden="true"
                    >
                      <AppIcon v-if="edit.updatedBy.type === 'token'" :icon="KeyRound" :size="10" />
                      <template v-else>{{ initials(edit.editor) }}</template>
                    </span>
                    {{ edit.editor }}
                  </span>
                </span>
              </span>
              <AppTooltip :text="dates.dateTime(edit.record.meta.updatedAt)" align="end">
                <time
                  :id="`recent-${edit.record.id}-time`"
                  class="dashboard__row-time"
                  :datetime="edit.record.meta.updatedAt"
                  >{{ dates.relative(edit.record.meta.updatedAt, now) }}</time
                >
              </AppTooltip>
            </RouterLink>
          </li>
        </ol>
      </section>

      <section class="dashboard__card dashboard__weeks" aria-labelledby="dashboard-weeks">
        <header class="dashboard__card-header">
          <h2 id="dashboard-weeks" class="dashboard__title">{{ t('panel.dashboard.weeks') }}</h2>
          <span class="dashboard__range">
            {{ dates.shortDate(overview.weeks[0]?.start ?? '') }} –
            {{ t('panel.dashboard.thisWeek') }}
          </span>
        </header>
        <WeeklyChart
          :series="chartSeries"
          :weeks="chartWeeks"
          :summary="chartSummary"
          :caption="t('panel.dashboard.weeks')"
          :empty-text="t('panel.dashboard.noActivity')"
        />
      </section>
    </div>
  </PageColumn>
</template>

<style lang="scss" scoped>
.dashboard {
  display: grid;
  gap: var(--space-l);
  padding-block: var(--space-l) var(--space-xl);

  &__welcome {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: var(--space-xs) var(--space-m);
    align-items: center;
  }

  &__hello {
    min-width: 0;
  }

  &__greeting {
    margin: 0;
    font-size: var(--text-2xl);
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.015em;
  }

  &__intro {
    margin: 0.125rem 0 0;
    color: var(--color-muted);
  }

  &__status {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
    align-self: start;
    min-height: 1.5rem;
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-faint);

    &[data-status='ok']::before,
    &[data-status='error']::before {
      width: 0.375rem;
      height: 0.375rem;
      background: var(--color-success-fill);
      border-radius: 50%;
      box-shadow: 0 0 0 3px var(--color-success-soft);
      content: '';
    }

    &[data-status='error'] {
      color: var(--color-danger);

      &::before {
        background: var(--color-danger);
        box-shadow: 0 0 0 3px var(--color-danger-soft);
      }
    }
  }

  &__shortcuts {
    display: flex;
    flex-wrap: wrap;
    grid-column: 1 / -1;
    gap: var(--space-xs);
    align-items: center;
    margin-top: var(--space-s);
  }

  &__shortcuts-label {
    margin-right: var(--space-2xs);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__shortcut {
    max-width: 100%;
    padding-left: var(--space-xs);
    overflow: hidden;
    text-overflow: ellipsis;

    .app-icon {
      color: var(--color-accent);
    }
  }

  &__card {
    min-width: 0;
    padding: var(--space-m);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
    box-shadow: var(--shadow);
  }

  &__card-header {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-width: 0;
    min-height: var(--control-height-compact);
  }

  &__tile {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.75rem;
    height: 1.75rem;
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: var(--radius);

    &--small {
      width: 1.5rem;
      height: 1.5rem;
      border-radius: var(--radius-s);
    }
  }

  &__title {
    min-width: 0;
    margin: 0;
    overflow: hidden;
    font-size: var(--text-m);
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__header-action {
    margin-left: auto;
  }

  &__note-form {
    display: grid;
    gap: var(--space-s);
    margin-top: var(--space-s);
  }

  &__note-actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }

  &__note-body {
    max-width: 48rem;
    overflow-wrap: anywhere;

    // Below the heading for those who write the note; at the top for readers.
    .dashboard__card-header ~ & {
      margin-top: var(--space-s);
    }

    :deep(> :first-child) {
      margin-top: 0;
    }

    :deep(> :last-child) {
      margin-bottom: 0;
    }

    :deep(h2),
    :deep(h3),
    :deep(h4) {
      margin: var(--space-m) 0 var(--space-xs);
      font-size: var(--text-l);
    }

    :deep(p),
    :deep(ul),
    :deep(ol),
    :deep(blockquote) {
      margin: 0 0 var(--space-s);
    }

    :deep(blockquote) {
      padding-left: var(--space-s);
      color: var(--color-muted);
      border-left: 2px solid var(--color-border-strong);
    }

    :deep(a) {
      color: var(--color-accent);
    }
  }

  &__note > &__muted {
    margin: var(--space-s) 0 0;
  }

  &__message {
    margin: 0;
    color: var(--color-danger);
  }

  &__section-title {
    margin: 0 0 var(--space-s);
    font-size: var(--text-s);
    font-weight: 600;
    color: var(--color-muted);
  }

  &__models {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr));
    gap: var(--space-s);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__model {
    display: flex;
    flex-direction: column;
    gap: var(--space-s);
    height: 100%;
    color: inherit;
    text-decoration: none;
    transition: border-color 0.12s;

    &:hover {
      border-color: var(--color-border-strong);
    }

    &:hover .dashboard__chevron {
      color: var(--color-muted);
      transform: translateX(2px);
    }
  }

  &__chevron {
    margin-left: auto;
    color: var(--color-border-strong);
    transition:
      color 0.12s,
      transform 0.12s;
  }

  &__count {
    display: flex;
    gap: 0.375rem;
    align-items: baseline;
    margin-top: var(--space-2xs);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__number {
    font-size: 1.75rem;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.02em;
    color: var(--color-text);
  }

  &__shares {
    display: flex;
    gap: 2px;
    height: 0.375rem;
    background: var(--color-neutral-soft);
    border-radius: 999px;
  }

  &__share {
    flex-basis: 0;
    min-width: 0.375rem;
    border-radius: 999px;

    &--published {
      background: var(--color-success-fill);
    }

    &--changed {
      background: var(--color-warning-fill);
    }

    &--draft {
      background: var(--color-faint);
    }
  }

  &__legend {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-s);
    margin-top: auto;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__legend-item {
    display: inline-flex;
    gap: 0.3125rem;
    align-items: center;

    &::before {
      width: 0.375rem;
      height: 0.375rem;
      border-radius: 50%;
      content: '';
    }

    &--published::before {
      background: var(--color-success-fill);
    }

    &--changed::before {
      background: var(--color-warning-fill);
    }

    &--draft::before {
      background: var(--color-faint);
    }

    &--none {
      color: var(--color-faint);

      &::before {
        background: var(--color-border-strong);
      }
    }
  }

  &__singleton {
    margin-top: var(--space-2xs);
  }

  &__open {
    margin-top: auto;
    font-size: var(--text-s);
    font-weight: 500;
    color: var(--color-accent);
  }

  &__muted {
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__activity {
    display: grid;
    grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
    gap: var(--space-l);
    align-items: start;
  }

  &__recent {
    padding-bottom: var(--space-2xs);
  }

  &__empty {
    margin: var(--space-s) 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__rows {
    margin: var(--space-xs) calc(-1 * var(--space-xs)) 0;
    padding: 0;
    list-style: none;

    li + li {
      border-top: 1px solid var(--color-border);
    }
  }

  &__row {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    gap: var(--space-s);
    align-items: center;
    padding: var(--space-xs);
    color: inherit;
    text-decoration: none;
    border-radius: var(--radius-m);
    transition: background-color 0.12s;

    &:hover {
      background: var(--color-hover);
    }

    &:focus-visible {
      outline-offset: -2px;
    }
  }

  &__row-main {
    display: grid;
    gap: 0.125rem;
    min-width: 0;
  }

  &__row-title {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-width: 0;
  }

  &__row-name {
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-m);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__row-meta {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-width: 0;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__row-model {
    flex: none;
  }

  &__editor {
    display: inline-flex;
    gap: 0.3125rem;
    align-items: center;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;

    &::before {
      width: 2px;
      height: 2px;
      margin-right: 0.1875rem;
      background: var(--color-faint);
      border-radius: 50%;
      content: '';
    }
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

  &__row-time {
    font-size: var(--text-xs);
    color: var(--color-faint);
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  &__weeks {
    display: grid;
    gap: var(--space-m);
  }

  &__range {
    margin-left: auto;
    font-size: var(--text-xs);
    color: var(--color-faint);
    white-space: nowrap;
  }
}

@media (width < 64rem) {
  .dashboard__activity {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (width < 40rem) {
  .dashboard__welcome {
    grid-template-columns: minmax(0, 1fr);
  }

  // The label takes its own line, and the buttons wrap below it.
  .dashboard__shortcuts-label {
    flex-basis: 100%;
  }
}
</style>
