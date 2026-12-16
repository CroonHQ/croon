<script setup lang="ts">
import {
  Archive,
  ArrowLeftRight,
  ArrowRight,
  ArrowUpDown,
  CircleCheck,
  History,
  Info,
  KeyRound,
  Minus,
  OctagonAlert,
  Pencil,
  Plus,
  Sprout,
  TriangleAlert,
  UserRound,
  type LucideIcon,
} from '@lucide/vue'
import { computed, onMounted, ref, shallowRef } from 'vue'
import { I18nT, useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import ApplyChangesDialog from '../components/ApplyChangesDialog.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { isActive } from '../schema/conversion'
import {
  applyBlock,
  changeCounts,
  historyKind,
  historyMigrations,
  describeHistoryPlan,
  historyPlan,
  historySeeders,
  historyTellsBackup,
  type ApplyJob,
  type MigrationOutcome,
  type SchemaApplication,
  type SchemaHistory,
} from '../schema/schemaApply'
import {
  changeRows,
  changesState,
  describeMigrationProblem,
  describeMigrationStep,
  describeRow,
  describeSeederIssue,
  describeStepRecords,
  groupChanges,
  migrationRecords,
  migrationTitle,
  rowAction,
  rowField,
  rowNotice,
  rowTag,
  schemaFileErrors,
  type ChangeOrigin,
  type SchemaChangeGroup,
  type SchemaChanges,
  type SchemaRowAction,
} from '../schema/schemaChanges'
import { useSchema } from '../schema/useSchema'
import { actorName } from '../users/users'

/**
 * Schema › Changes: what the schema files hold that the database has
 * not applied yet (`schema.changes`), after a pull or an upload changed
 * them outside the panel, in plain words. Beside the Apply button, one
 * sentence says what applying will do. Changes are grouped by model, with
 * the languages, and the menu and model order, on their own; each row
 * says in a sentence what it does (types named as the field type picker
 * names them, a field's settings folded into its type change), whether it
 * touches stored content, and whether it needs a migration: one covered by
 * a pending migration is tagged so, and one none covers keeps every change
 * from being applied (it must be made in a development installation, which
 * writes the migration). The pending migrations come first, each named by
 * what it does, with the records it goes through or deletes and why it
 * cannot run here, if it cannot. The production seeders not run here yet
 * follow, under Initial data: records created after the changes are
 * applied, only if they do not exist, each with how it is created and why
 * it cannot run or what will differ. File names and descriptions written
 * by the other installation are a detail, folded away. Apply changes opens
 * the dialog that checks, backs up, migrates, applies them, and runs the
 * seeders (resuming a job left running); the history of what was applied
 * follows, a page at a time, each backup linked for admins to Settings ›
 * Backups with that backup marked.
 */
const SKELETON_ROWS = 3
const HISTORY_PAGE = 20

const { t, n, locale } = useI18n()
const dates = useDateFormat()
const schema = useSchema()
const session = useSession()
const result = shallowRef<SchemaChanges | null>(null)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const history = ref<SchemaApplication[]>([])
const historyNext = ref<string | null>(null)
const loadingHistory = ref(false)
const applying = ref(false)
/** An apply left running or waiting for confirmation, resumed by the dialog. */
const activeJob = ref<ApplyJob | null>(null)

const state = computed(() => (result.value ? changesState(result.value) : null))
const groups = computed(() => groupChanges(result.value?.changes ?? []))
const migrations = computed(() => result.value?.migrations ?? [])
const seeders = computed(() => result.value?.seeders ?? [])
const summary = computed(() => changeCounts(result.value?.changes ?? []))
const errors = computed(() => (result.value ? schemaFileErrors(result.value) : []))
const blocked = computed(() => (result.value ? applyBlock(result.value) : 'invalid'))
/** The reasons the page already states in its own box need no second line. */
const blockedHint = computed(() =>
  blocked.value === 'invalid' || blocked.value === 'inSync' ? null : blocked.value,
)
const environment = computed(() => schema.status.value?.environment ?? 'development')
const translate = (key: string, params?: Record<string, unknown>, plural?: number) =>
  plural === undefined ? t(key, params ?? {}) : t(key, params ?? {}, plural)
const list = (items: string[]) =>
  new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(items)

/**
 * Where a change that needs a migration can be fixed: here, in a
 * development installation, or where the files were written.
 */
const origin = computed<ChangeOrigin>(() =>
  environment.value === 'development' ? 'development' : 'deployed',
)

function groupTitle(group: SchemaChangeGroup): string {
  if (group.model) return group.model.label

  return t(`panel.schemaChanges.${group.kind}`)
}

const ACTION_ICONS: Record<SchemaRowAction, LucideIcon> = {
  added: Plus,
  removed: Minus,
  changed: Pencil,
  reordered: ArrowUpDown,
}

/**
 * The rows of each group as the list shows them: what each does (its
 * icon), the field it is about, its sentences, its tag, and, unless it is
 * safe, what applying it will do and what to do about it.
 */
const groupRows = computed(() =>
  groups.value.map((group, groupIndex) => ({
    group,
    rows: changeRows(group.changes).map((row, rowIndex) => {
      const notice = rowNotice(row, origin.value)

      return {
        key: row.key,
        action: rowAction(row),
        field: rowField(row),
        lines: describeRow(row, translate, list),
        tag: rowTag(row),
        notice,
        // A row that blocks applying says why and what to do; Apply points to it.
        noticeId: notice?.startsWith('blocked')
          ? `schema-changes-blocked-${groupIndex}-${rowIndex}`
          : undefined,
      }
    }),
  })),
)

/** The notices of the rows that block applying, which explain the disabled button. */
const blockingNotices = computed(() =>
  groupRows.value.flatMap(({ rows }) =>
    rows.flatMap((row) => (row.noticeId ? [row.noticeId] : [])),
  ),
)

/**
 * Why the changes cannot be applied, in a line above the list; a change
 * that needs a migration says so, with what to do, in its own row.
 */
const blockedText = computed(() =>
  blockedHint.value === null || blockedHint.value === 'needsMigration'
    ? ''
    : t(`panel.schemaApply.blocked.${blockedHint.value}`),
)

/** What a migration did to the records, as "3 kept · 1 rewritten"; null when not kept. */
function outcomeText(outcome: Required<MigrationOutcome> | null): string | null {
  if (outcome === null) return null

  const parts = (['kept', 'changed', 'cleared', 'deleted'] as const)
    .filter((key) => outcome[key] > 0)
    .map((key) => t(`panel.schemaApply.outcomes.${key}`, { n: n(outcome[key]) }, outcome[key]))

  return parts.length > 0 ? parts.join(' · ') : t('panel.schemaApply.outcomes.none')
}

/**
 * The history as the list shows it: who applied each entry and where, what
 * it did in one sentence, then a line for each migration it ran with what
 * it did to the records, the records of initial data it created, and the
 * backup made before it.
 */
const historyEntries = computed(() =>
  history.value.map((entry: SchemaApplication) => {
    const kind = historyKind(entry)
    const migrationsRun = historyMigrations(entry, translate)
    const seeded = historySeeders(entry)

    return {
      entry,
      actorIcon: entry.actor.type === 'token' ? KeyRound : UserRound,
      title:
        kind === 'plan'
          ? describeHistoryPlan(historyPlan(entry), translate, list)
          : t(`panel.schemaApply.history.${kind}`),
      migrations: migrationsRun.run.map((migration) => ({
        ...migration,
        outcome: outcomeText(migration.outcome),
      })),
      skipped: migrationsRun.skipped,
      seeders:
        seeded.created + seeded.skipped === 0
          ? null
          : [
              seeded.created > 0
                ? t(
                    'panel.schemaApply.history.seedersCreated',
                    { n: n(seeded.created) },
                    seeded.created,
                  )
                : '',
              seeded.skipped > 0
                ? t(
                    'panel.schemaApply.history.seedersSkipped',
                    { n: n(seeded.skipped) },
                    seeded.skipped,
                  )
                : '',
            ]
              .filter(Boolean)
              .join(' · '),
    }
  }),
)

async function load(): Promise<void> {
  try {
    const [changes, jobs] = await Promise.all([
      operation<SchemaChanges>('schema.changes'),
      operation<{ jobs: ApplyJob[] }>('jobs.list'),
    ])
    result.value = changes
    activeJob.value = jobs.jobs.find((job) => job.kind === 'schema.apply' && isActive(job)) ?? null
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

/** Loads the history again from the start, or its next page. */
async function loadHistory(more = false): Promise<void> {
  loadingHistory.value = true

  try {
    const page = await operation<SchemaHistory>('schema.history', {
      limit: HISTORY_PAGE,
      ...(more && historyNext.value ? { before: historyNext.value } : {}),
    })
    history.value = more ? [...history.value, ...page.applications] : page.applications
    historyNext.value = page.next
  } catch {
    // Without its history the screen still lists the changes.
  } finally {
    loadingHistory.value = false
  }
}

function onJob(job: ApplyJob): void {
  activeJob.value = isActive(job) ? job : null

  // A failed or cancelled apply may have found the files changed: list them as they are now.
  if (job.state === 'failed' || job.state === 'cancelled') void reload()
}

async function reload(): Promise<void> {
  await Promise.all([load(), loadHistory()])
}

async function onApplied(): Promise<void> {
  activeJob.value = null
  await reload()
}

onMounted(reload)
</script>

<template>
  <PageColumn class="schema-changes" :aria-busy="loadState === 'loading'">
    <PageHeader :title="t('panel.schemaChanges.title')" docs="schemaChanges">
      <template #meta>
        {{ t('panel.schemaChanges.intro') }}
      </template>
      <template v-if="loadState === 'ready'" #actions>
        <AppButton
          :disabled="blocked !== null && activeJob === null"
          :aria-describedby="
            activeJob !== null
              ? undefined
              : blockedText
                ? 'schema-changes-apply-hint'
                : blockingNotices.join(' ') || undefined
          "
          @click="applying = true"
        >
          {{ t(activeJob ? 'panel.schemaApply.resume' : 'panel.schemaApply.open') }}
        </AppButton>
      </template>
    </PageHeader>

    <div class="schema-changes__body">
      <p
        v-if="loadState === 'ready' && blockedText && activeJob === null"
        id="schema-changes-apply-hint"
        class="schema-changes__apply-hint"
      >
        {{ blockedText }}
      </p>
      <p v-if="loadState === 'failed'" class="schema-changes__error" role="alert">
        {{ t('panel.schemaChanges.loadFailed') }}
      </p>
      <div v-else-if="loadState === 'loading'" class="schema-changes__groups">
        <template v-if="showSkeleton">
          <AppSkeleton v-for="row in SKELETON_ROWS" :key="row" height="3.25rem" />
        </template>
      </div>
      <AppNotice v-else-if="state === 'invalid'" tone="danger" :icon="TriangleAlert">
        {{ t('panel.schemaChanges.invalid') }}
        <template #details>
          <ul class="schema-changes__errors">
            <li v-for="error in errors" :key="error.key">
              <code>{{ error.file }}</code>
              <template v-if="error.line !== null"
                >, {{ t('panel.schemaChanges.line', { line: error.line }) }}</template
              >
              <template v-if="error.path !== null">
                · <code>{{ error.path }}</code></template
              >
              ·
              {{
                error.code === 'newer_format' ? t('panel.schemaChanges.newerFormat') : error.code
              }}
            </li>
          </ul>
        </template>
      </AppNotice>
      <AppNotice v-else-if="state === 'unknownBaseline'" :icon="TriangleAlert">
        {{ t('panel.schemaChanges.unknownBaseline') }}
      </AppNotice>
      <EmptyState
        v-else-if="state === 'rewritten'"
        :icon="Info"
        :title="t('panel.schemaChanges.rewritten')"
        :text="t('panel.schemaChanges.rewrittenText')"
      />
      <EmptyState
        v-else-if="state === 'inSync'"
        :icon="CircleCheck"
        :title="t('panel.schemaChanges.inSync')"
        :text="t('panel.schemaChanges.inSyncText')"
      />
      <div v-else class="schema-changes__groups">
        <dl class="schema-changes__summary">
          <div
            v-for="item in summary"
            :key="item.key"
            class="schema-changes__stat"
            :class="[
              `schema-changes__stat--${item.key}`,
              { 'schema-changes__stat--none': item.count === 0 },
            ]"
          >
            <dt class="schema-changes__stat-label">
              {{ t(`panel.schemaChanges.${item.label}`, item.count) }}
            </dt>
            <dd class="schema-changes__stat-count">{{ n(item.count) }}</dd>
          </div>
        </dl>
        <section
          v-if="migrations.length > 0"
          class="schema-changes__group"
          aria-labelledby="schema-changes-migrations"
        >
          <h2 id="schema-changes-migrations" class="schema-changes__heading">
            {{ t('panel.schemaChanges.migrations') }}
          </h2>
          <p class="schema-changes__apply-hint">{{ t('panel.schemaChanges.migrationsIntro') }}</p>
          <ul class="schema-changes__list">
            <li
              v-for="migration in migrations"
              :key="migration.id"
              class="schema-changes__change schema-changes__migration"
            >
              <span class="schema-changes__lines">
                <strong>{{ migrationTitle(migration, translate) }}</strong>
                <span v-if="migrationRecords(migration, translate)">
                  {{ migrationRecords(migration, translate) }}
                </span>
                <ol v-if="migration.steps.length > 1" class="schema-changes__steps">
                  <li v-for="(migrationStep, index) in migration.steps" :key="index">
                    {{ describeMigrationStep(migrationStep, translate) }}
                    {{ describeStepRecords(migrationStep, translate) }}
                  </li>
                </ol>
                <span class="schema-changes__entry-meta">
                  {{
                    t(`panel.schemaChanges.migrationStates.${migration.state}`, {
                      date: dates.dateTime(migration.createdAt),
                    })
                  }}
                </span>
                <span
                  v-for="(problem, index) in migration.problems"
                  :key="`problem-${index}`"
                  class="schema-changes__problem"
                  role="alert"
                >
                  <AppIcon :icon="TriangleAlert" :size="12" />
                  {{ describeMigrationProblem(problem, translate) }}
                </span>
                <details class="schema-changes__details">
                  <summary>{{ t('panel.schemaChanges.details') }}</summary>
                  <dl class="schema-changes__facts">
                    <dt>{{ t('panel.schemaChanges.migrationDescription') }}</dt>
                    <dd>{{ migration.description }}</dd>
                    <dt>{{ t('panel.schemaChanges.file') }}</dt>
                    <dd>
                      <code>{{ migration.file }}</code>
                    </dd>
                  </dl>
                </details>
              </span>
            </li>
          </ul>
        </section>
        <section
          v-for="{ group, rows } in groupRows"
          :key="group.key"
          class="schema-changes__group"
          :aria-labelledby="`schema-changes-${group.key}`"
        >
          <h2 :id="`schema-changes-${group.key}`" class="schema-changes__heading">
            {{ groupTitle(group) }}
            <code v-if="group.model" class="schema-changes__api-key">{{ group.model.apiKey }}</code>
            <span v-if="group.model" class="schema-changes__kind">
              {{ t(`panel.kinds.${group.model.kind}`) }}
            </span>
          </h2>
          <ul class="schema-changes__list">
            <li
              v-for="row in rows"
              :key="row.key"
              class="schema-changes__change"
              :class="`schema-changes__change--${row.tag}`"
            >
              <div class="schema-changes__change-head">
                <span
                  class="schema-changes__action"
                  :class="`schema-changes__action--${row.action}`"
                  :title="t(`panel.schemaChanges.actions.${row.action}`)"
                >
                  <AppIcon :icon="ACTION_ICONS[row.action]" :size="14" />
                  <span class="visually-hidden">{{
                    t(`panel.schemaChanges.actions.${row.action}`)
                  }}</span>
                </span>
                <span class="schema-changes__lines">
                  <span v-if="row.field" class="schema-changes__subject">
                    <strong>{{ row.field.label || row.field.apiKey }}</strong>
                    <code class="schema-changes__api-key">{{ row.field.apiKey }}</code>
                  </span>
                  <span
                    v-for="(line, lineIndex) in row.lines"
                    :key="lineIndex"
                    class="schema-changes__line"
                    :class="{ 'schema-changes__line--secondary': lineIndex > 0 }"
                  >
                    {{ line.text }}
                    <span v-if="line.rename" class="schema-changes__rename">
                      <code>{{ line.rename.from }}</code>
                      <AppIcon :icon="ArrowRight" :size="12" />
                      <span class="visually-hidden">{{ t('panel.schemaChanges.to') }}</span>
                      <code>{{ line.rename.to }}</code>
                    </span>
                    <span v-if="line.transition" class="schema-changes__transition">
                      <span class="schema-changes__type">{{ line.transition.from }}</span>
                      <AppIcon :icon="ArrowRight" :size="12" />
                      <span class="visually-hidden">{{ t('panel.schemaChanges.to') }}</span>
                      <span class="schema-changes__type schema-changes__type--to">{{
                        line.transition.to
                      }}</span>
                    </span>
                  </span>
                </span>
                <AppTooltip
                  v-if="row.tag === 'safe'"
                  class="schema-changes__badge"
                  :text="t('panel.schemaChanges.safeHelp')"
                  align="end"
                >
                  <template #default="{ id }">
                    <span
                      class="schema-changes__tag schema-changes__tag--safe"
                      tabindex="0"
                      :aria-describedby="id"
                    >
                      {{ t('panel.schemaChanges.tags.safe') }}
                    </span>
                  </template>
                </AppTooltip>
                <span
                  v-else
                  class="schema-changes__tag schema-changes__badge"
                  :class="`schema-changes__tag--${row.tag}`"
                >
                  <AppIcon
                    :icon="row.tag === 'migration' ? OctagonAlert : TriangleAlert"
                    :size="12"
                  />
                  {{ t(`panel.schemaChanges.tags.${row.tag}`) }}
                </span>
              </div>
              <div
                v-if="row.noticeId"
                :id="row.noticeId"
                class="schema-changes__notice"
                :class="`schema-changes__notice--${row.tag}`"
              >
                <strong>{{ t(`panel.schemaChanges.notices.${row.notice}.title`) }}</strong>
                <ol class="schema-changes__notice-steps">
                  <li v-for="step in ['undo', 'remake', 'finish']" :key="step">
                    {{ t(`panel.schemaChanges.notices.${row.notice}.${step}`) }}
                  </li>
                </ol>
              </div>
              <p
                v-else-if="row.notice"
                class="schema-changes__notice"
                :class="`schema-changes__notice--${row.tag}`"
              >
                {{ t(`panel.schemaChanges.notices.${row.notice}`) }}
              </p>
            </li>
          </ul>
        </section>
        <section
          v-if="seeders.length > 0"
          class="schema-changes__group"
          aria-labelledby="schema-changes-seeders"
        >
          <h2 id="schema-changes-seeders" class="schema-changes__heading">
            {{ t('panel.schemaChanges.seeders') }}
          </h2>
          <p class="schema-changes__apply-hint">
            {{ t('panel.schemaChanges.seedersIntro', { n: seeders.length }, seeders.length) }}
          </p>
          <ul class="schema-changes__list">
            <li v-for="seeder in seeders" :key="seeder.id" class="schema-changes__change">
              <span class="schema-changes__lines">
                <strong>{{ seeder.title || t('panel.schemaChanges.seederUntitled') }}</strong>
                <span class="schema-changes__entry-meta">
                  {{
                    t(`panel.schemaChanges.seederCreated.${seeder.status}`, {
                      model: seeder.model?.label ?? t('panel.schemaChanges.seederNoModel'),
                    })
                  }}
                </span>
                <span
                  v-for="(problem, index) in seeder.problems"
                  :key="`problem-${index}`"
                  class="schema-changes__problem"
                  role="alert"
                >
                  <AppIcon :icon="TriangleAlert" :size="12" />
                  {{ describeSeederIssue(problem, translate) }}
                </span>
                <span
                  v-for="(note, index) in seeder.notes"
                  :key="`note-${index}`"
                  class="schema-changes__entry-meta"
                >
                  {{ describeSeederIssue(note, translate) }}
                </span>
                <details class="schema-changes__details">
                  <summary>{{ t('panel.schemaChanges.details') }}</summary>
                  <dl class="schema-changes__facts">
                    <dt>{{ t('panel.schemaChanges.file') }}</dt>
                    <dd>
                      <code>{{ seeder.file }}</code>
                    </dd>
                  </dl>
                </details>
              </span>
            </li>
          </ul>
        </section>
      </div>

      <section
        v-if="loadState === 'ready'"
        class="schema-changes__history"
        aria-labelledby="schema-changes-history"
      >
        <h2 id="schema-changes-history" class="schema-changes__subtitle">
          {{ t('panel.schemaApply.historyTitle') }}
        </h2>
        <EmptyState
          v-if="history.length === 0 && !loadingHistory"
          compact
          :icon="History"
          :title="t('panel.schemaApply.historyEmpty')"
        />
        <ul v-else class="schema-changes__list">
          <li
            v-for="{
              entry,
              actorIcon,
              title,
              migrations: ran,
              skipped,
              seeders: seeded,
            } in historyEntries"
            :key="entry.id"
            class="schema-changes__entry"
          >
            <div class="schema-changes__entry-head">
              <AppIcon :icon="actorIcon" :size="14" class="schema-changes__entry-actor-icon" />
              <strong>{{ actorName(entry.actor, t) }}</strong>
              <span class="schema-changes__environment">{{
                t(`panel.environments.${entry.environment}`)
              }}</span>
              <time class="schema-changes__entry-date" :datetime="entry.createdAt">{{
                dates.dateTime(entry.createdAt)
              }}</time>
            </div>
            <p class="schema-changes__entry-title">{{ title }}</p>
            <ul class="schema-changes__facts-list">
              <li v-for="migration in ran" :key="migration.id" class="schema-changes__fact">
                <AppIcon :icon="ArrowLeftRight" :size="13" />
                <span>
                  {{ migration.name }}
                  <span v-if="migration.outcome" class="schema-changes__fact-detail">
                    · {{ migration.outcome }}</span
                  >
                </span>
              </li>
              <li v-if="skipped > 0" class="schema-changes__fact">
                <AppIcon :icon="Info" :size="13" />
                <span>{{ t('panel.schemaApply.historySkipped', { n: skipped }, skipped) }}</span>
              </li>
              <li v-if="seeded" class="schema-changes__fact">
                <AppIcon :icon="Sprout" :size="13" />
                <span>{{ seeded }}</span>
              </li>
              <li
                v-if="entry.invalidRecords > 0"
                class="schema-changes__fact schema-changes__fact--warning"
              >
                <AppIcon :icon="TriangleAlert" :size="13" />
                <span>{{
                  t(
                    'panel.schemaApply.historyInvalid',
                    { n: entry.invalidRecords },
                    entry.invalidRecords,
                  )
                }}</span>
              </li>
              <li v-if="historyTellsBackup(entry)" class="schema-changes__fact">
                <AppIcon :icon="Archive" :size="13" />
                <span>
                  <I18nT v-if="entry.backup" keypath="panel.schemaApply.historyBackup">
                    <template #file>
                      <RouterLink
                        v-if="session.can('project.manage')"
                        :to="{ name: 'backups', query: { backup: entry.backup } }"
                        >{{ entry.backup }}</RouterLink
                      >
                      <template v-else>{{ entry.backup }}</template>
                    </template>
                  </I18nT>
                  <template v-else>{{ t('panel.schemaApply.historyNoBackup') }}</template>
                </span>
              </li>
            </ul>
          </li>
        </ul>
        <div v-if="historyNext">
          <AppButton variant="secondary" :busy="loadingHistory" @click="loadHistory(true)">
            {{ t('panel.schemaApply.loadMore') }}
          </AppButton>
        </div>
      </section>
    </div>
    <ApplyChangesDialog
      v-if="result?.hash || activeJob"
      v-model:open="applying"
      :hash="result?.hash ?? activeJob?.input.hash ?? ''"
      :environment="environment"
      :job="activeJob"
      @job="onJob"
      @applied="onApplied"
      @outdated="reload"
    />
  </PageColumn>
</template>

<style lang="scss" scoped>
.schema-changes {
  &__body {
    display: grid;
    gap: var(--space-m);
    padding-bottom: var(--space-xl);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__errors {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding-left: var(--space-m);
    font-size: var(--text-s);
  }

  &__groups {
    display: grid;
    gap: var(--space-m);
  }

  &__group {
    display: grid;
    gap: var(--space-xs);
  }

  &__heading {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: baseline;
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__api-key,
  &__kind {
    font-size: var(--text-xs);
    font-weight: 400;
    color: var(--color-faint);
  }

  &__list {
    display: grid;
    gap: 0.375rem;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__change {
    display: grid;
    gap: var(--space-xs);
    padding: var(--space-s);
    font-size: var(--text-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: 9px;

    &--migration {
      border-color: color-mix(in srgb, var(--color-danger) 45%, var(--color-border));
    }
  }

  &__change-head {
    display: flex;
    gap: var(--space-xs);
    align-items: flex-start;
  }

  &__action {
    display: inline-grid;
    flex: none;
    place-items: center;
    width: 1.5rem;
    height: 1.5rem;
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 6px;

    &--added {
      color: var(--color-success);
      background: var(--color-success-soft);
    }

    &--removed {
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }
  }

  &__lines {
    display: grid;
    flex: 1;
    gap: var(--space-2xs);
    min-width: 0;
    padding-top: 0.125rem;
  }

  &__subject {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: baseline;
  }

  &__line--secondary {
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__transition {
    display: inline-flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
    align-items: center;
    margin-left: var(--space-2xs);
    color: var(--color-muted);
    vertical-align: middle;
  }

  &__type {
    padding: 0.0625rem var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 500;
    color: var(--color-text);
    background: var(--color-neutral-soft);
    border: 1px solid var(--color-border);
    border-radius: 6px;

    &--to {
      color: var(--color-accent-text);
      background: var(--color-accent-soft);
      border-color: transparent;
    }
  }

  &__notice {
    margin: 0;
    padding: var(--space-xs) var(--space-s);
    font-size: var(--text-xs);
    line-height: 1.5;
    border-radius: 6px;

    &--migration {
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }

    &--covered,
    &--data {
      color: var(--color-text);
      background: var(--color-warning-soft);
    }
  }

  &__notice-steps {
    margin: var(--space-2xs) 0 0;
    padding-left: var(--space-m);
  }

  &__rename {
    display: inline-flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
    align-items: baseline;
    color: var(--color-muted);
  }

  &__apply-hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__history {
    display: grid;
    gap: var(--space-xs);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);
    font-weight: 600;
  }

  &__entry {
    display: grid;
    gap: var(--space-2xs);
    padding: var(--space-s);
    font-size: var(--text-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: 9px;
  }

  &__entry-head {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  &__entry-actor-icon {
    color: var(--color-muted);
  }

  &__environment {
    padding: 0 var(--space-xs);
    font-size: var(--text-xs);
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 999px;
  }

  &__entry-date {
    margin-left: auto;
    font-size: var(--text-xs);
    font-variant-numeric: tabular-nums;
    color: var(--color-muted);
  }

  &__entry-title {
    margin: 0;
    font-weight: 600;
  }

  &__facts-list {
    display: grid;
    gap: 0.125rem;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__fact {
    display: flex;
    gap: var(--space-xs);
    align-items: baseline;
    color: var(--color-muted);

    :deep(svg) {
      flex: none;
      transform: translateY(0.125rem);
    }

    &--warning {
      color: var(--color-danger);
    }
  }

  &__fact-detail {
    color: var(--color-text);
  }

  &__entry-meta {
    color: var(--color-muted);
  }

  &__details {
    font-size: var(--text-xs);
    color: var(--color-muted);

    summary {
      cursor: pointer;
      width: max-content;
    }
  }

  &__facts {
    display: grid;
    grid-template-columns: max-content minmax(0, 1fr);
    gap: 0.125rem var(--space-xs);
    margin: var(--space-2xs) 0 0;

    dd {
      margin: 0;
      overflow-wrap: anywhere;
    }
  }

  &__steps {
    display: grid;
    gap: 0.125rem;
    margin: 0;
    padding-left: var(--space-m);
  }

  &__problem {
    display: inline-flex;
    gap: 0.25rem;
    align-items: baseline;
    color: var(--color-danger);
  }

  &__summary {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    margin: 0;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__stat {
    display: flex;
    flex-direction: column-reverse;
    gap: 0.125rem;
    padding: var(--space-s) var(--space-m);

    & + & {
      border-left: 1px solid var(--color-border);
    }

    &--safe .schema-changes__stat-count {
      color: var(--color-accent-text);
    }

    &--data .schema-changes__stat-count {
      color: var(--color-warning);
    }

    &--none .schema-changes__stat-count {
      color: var(--color-muted);
    }
  }

  &__stat-label {
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__stat-count {
    margin: 0;
    font-size: var(--text-2xl);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
  }

  &__badge {
    flex: none;
  }

  &__tag {
    display: inline-flex;
    flex: none;
    gap: 0.25rem;
    align-items: center;
    padding: 0.0625rem var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 500;
    white-space: nowrap;
    border-radius: 999px;

    &--safe {
      cursor: help;
      color: var(--color-muted);
      background: var(--color-neutral-soft);
    }

    &--covered,
    &--data {
      color: var(--color-warning);
      background: var(--color-warning-soft);
    }

    &--migration {
      font-weight: 600;
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }
  }
}
</style>
