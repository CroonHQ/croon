<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import { recordTitle } from '../content/recordTitle'
import type { EditorRecord } from '../content/types'
import { useProject } from '../project/useProject'
import { createLoopGuard, progressPercent, runJob } from '../schema/conversion'
import {
  applyStages,
  changeCounts,
  confirmation,
  invalidFields,
  migrationConflicts,
  migrationReports,
  namedRecords,
  rowLinks,
  VERIFY_WAIT_MS,
  waitsToVerify,
  type ApplyJob,
  type Environment,
} from '../schema/schemaApply'
import { describeMigrationStep, migrationTitle } from '../schema/schemaChanges'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import ValueExamples from './ValueExamples.vue'

/**
 * Applies the pending schema changes the person reviewed (`hash`): starts
 * `schema.apply`, runs its check batch by batch while the dialog stays open,
 * and shows the report: the counts of changes, what each pending migration
 * would do to the records of each step (kept, changed, cleared, left invalid,
 * clashing in a unique field, deleted, with links to some, named by their
 * titles as the record list names them), the value before and after of the
 * first records a step rewrites, the records each model would need fixed,
 * and the records of initial data (production seeders) it creates if
 * missing. A unique clash keeps it from being applied, as
 * for a conversion. Applying confirms the job with `backup: true` in staging
 * and production, where a backup is required, and in development when "Make a
 * backup first" stays checked (the default): the job makes the backup, runs
 * the migrations, applies, then runs the seeders, and the dialog shows each stage while it runs
 * it. Whoever manages the schema applies; making that backup needs no backup
 * permission. In production the last step asks to type the project's name, as
 * the gravest deletions do (`ConfirmDialog`). Once applied, the schema is
 * loaded again, so the sidebar and the Changes screen follow. Closing pauses
 * the job; opening it again with `job` resumes it.
 */
const props = defineProps<{
  hash: string
  environment: Environment
  job?: ApplyJob | null
}>()

/**
 * `outdated`: the server refused because the changes on screen are no
 * longer what the files hold, so the screen loads them again.
 */
const emit = defineEmits<{ job: [job: ApplyJob]; applied: []; outdated: [] }>()

/** Refusals that mean the reviewed changes are out of date. */
const OUTDATED = [
  'files_changed',
  'nothing_pending',
  'files_invalid',
  'needs_migration',
  'migration_mismatch',
  'seeder_invalid',
]
const open = defineModel<boolean>('open', { required: true })

/** Resolves after `ms` milliseconds, for the pause while the backup waits to be verified. */
function wait(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

const { t, te, n } = useI18n()
const router = useRouter()
const schema = useSchema()
const project = useProject()
const toasts = useToasts()
const { message, capture, clear } = useFormErrors()
const loops = createLoopGuard()

type Step = 'starting' | 'running' | 'report' | 'failed'

const step = ref<Step>('starting')
const current = ref<ApplyJob | null>(null)
const busy = ref(false)
const running = ref(false)
/** Development: whether to make a backup before applying. */
const withBackup = ref(true)
const confirming = ref(false)
/** The titles of the records the report names, by ID; loaded once the check ends. */
const titles = ref<Record<string, string>>({})

const report = computed(() => current.value?.report ?? null)
const counts = computed(() => changeCounts(report.value?.changes ?? []))
const invalidModels = computed(() => report.value?.invalid.models ?? [])
const required = computed(() => report.value?.backupRequired ?? props.environment !== 'development')
const percent = computed(() => (current.value ? progressPercent(current.value) : 0))
const stages = computed(() => (report.value ? applyStages(report.value) : []))
const migrations = computed(() => (report.value ? migrationReports(report.value) : []))
const clashing = computed(() => (report.value ? migrationConflicts(report.value) : false))
const seeders = computed(() => report.value?.seeders ?? [])
const translate = (key: string, params?: Record<string, unknown>, plural?: number) =>
  plural === undefined ? t(key, params ?? {}) : t(key, params ?? {}, plural)

/** The editor of a record a migration check names, in a new tab. */
function recordHref(model: string, id: string): string {
  return router.resolve({ name: 'record', params: { model, id } }).href
}

/** What to call a record the report names: its title, or the end of its ID without one. */
function recordName(id: string): string {
  return titles.value[id] || id.slice(-8)
}

/**
 * Names the records the report names as the record list does, model by
 * model, from the schema applied now (the one their records follow);
 * without titles they keep the end of their IDs.
 */
async function loadTitles(job: ApplyJob): Promise<void> {
  const primary = schema.localeCodes.value[0] ?? 'en'

  for (const [modelId, ids] of namedRecords(job.report)) {
    const model = schema.modelById(modelId)

    if (!model || ids.length === 0) continue

    try {
      const { records } = await operation<{ records: EditorRecord[] }>('records.list', {
        modelId,
        ids,
        limit: 100,
      })
      titles.value = {
        ...titles.value,
        ...Object.fromEntries(
          records.map((record) => [record.id, recordTitle(record, model, primary)]),
        ),
      }
    } catch {
      // Without titles the records keep the end of their IDs.
    }
  }
}
const typeName = computed(() =>
  confirmation(props.environment) === 'typeName' ? project.brand.value.name : undefined,
)

watch(open, async (isOpen) => {
  loops.stop()
  running.value = false

  if (!isOpen) return

  clear()
  busy.value = false
  withBackup.value = true
  titles.value = {}
  current.value = props.job ?? null

  if (current.value) {
    await follow(current.value)

    return
  }

  step.value = 'starting'
  busy.value = true

  try {
    const { job } = await operation<{ job: ApplyJob }>('schema.apply', { hash: props.hash })
    busy.value = false
    await follow(job)
  } catch (error) {
    refused(error)
    step.value = 'failed'
  } finally {
    busy.value = false
  }
})

/** Shows a job and runs it while it runs and the dialog stays open. */
async function follow(job: ApplyJob): Promise<void> {
  const stopped = loops.start()

  current.value = job
  step.value = stepOf(job)
  emit('job', job)
  running.value = true
  message.value = ''

  try {
    const last = await runJob(
      job,
      async (id) => {
        const next = (await operation<{ job: ApplyJob }>('jobs.run', { id })).job

        if (waitsToVerify(next.report)) await wait(VERIFY_WAIT_MS)

        return next
      },
      (seen) => {
        current.value = seen
        emit('job', seen)
      },
      () => stopped() || !open.value,
    )

    if (stopped()) return

    step.value = stepOf(last)

    if (step.value === 'report') void loadTitles(last)
    if (last.error !== null) message.value = reason(last.error)
    else if (last.state === 'done') await finish()
  } catch (error) {
    if (!stopped()) capture(error)
  } finally {
    if (!stopped()) running.value = false
  }
}

/** Shows a refusal, and tells the screen when it outdates what it lists. */
function refused(error: unknown): void {
  capture(error)

  if (error instanceof ApiError && error.reason !== null && OUTDATED.includes(error.reason)) {
    emit('outdated')
  }
}

function stepOf(job: ApplyJob): Step {
  if (job.state === 'checked') return 'report'
  if (job.state === 'failed' || job.state === 'cancelled') return 'failed'

  return 'running'
}

function reason(code: string): string {
  return te(`panel.reasons.${code}`) ? t(`panel.reasons.${code}`) : t('panel.errors.unexpected')
}

/** The Apply button: asks for the project's name in production, or confirms. */
async function apply(): Promise<void> {
  if (typeName.value !== undefined) {
    confirming.value = true

    return
  }

  await confirm()
}

async function confirm(): Promise<void> {
  if (!current.value) return

  busy.value = true
  clear()

  try {
    const { job } = await operation<{ job: ApplyJob }>('jobs.confirm', {
      id: current.value.id,
      ...(required.value || withBackup.value ? { backup: true } : {}),
    })
    confirming.value = false
    busy.value = false
    await follow(job)
  } catch (error) {
    refused(error)
    confirming.value = false
  } finally {
    busy.value = false
  }
}

async function finish(): Promise<void> {
  open.value = false
  toasts.show(t('panel.toasts.schemaApplied'))
  emit('applied')

  try {
    await schema.load()
  } catch {
    toasts.show(t('panel.toasts.schemaNotRefreshed'), 'error')
  }
}

/** Cancels a job that has not started applying, then closes. */
async function cancel(): Promise<void> {
  const job = current.value

  if (!job || (job.state !== 'checking' && job.state !== 'checked')) {
    open.value = false

    return
  }

  loops.stop()
  busy.value = true

  try {
    emit('job', (await operation<{ job: ApplyJob }>('jobs.cancel', { id: job.id })).job)
    open.value = false
  } catch (error) {
    capture(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="t('panel.schemaApply.title')"
    :description="
      t('panel.schemaApply.description', { environment: t(`panel.environments.${environment}`) })
    "
    :locked="busy || current?.state === 'converting'"
  >
    <div class="apply-changes">
      <p v-if="message" class="apply-changes__error" role="alert">{{ message }}</p>

      <p v-if="step === 'starting'" class="apply-changes__hint">
        {{ t('panel.schemaApply.starting') }}
      </p>

      <template v-else-if="step === 'running' && current">
        <div v-if="current.state === 'checking'" class="apply-changes__progress">
          <p class="apply-changes__label" role="status" aria-live="polite">
            {{ t('panel.schemaApply.checking', { percent }) }}
          </p>
          <progress
            class="apply-changes__bar"
            :value="percent"
            max="100"
            :aria-label="t('panel.schemaApply.progress')"
          />
        </div>
        <ol v-else class="apply-changes__stages" role="status" aria-live="polite">
          <li
            v-for="stage in stages"
            :key="stage.key"
            class="apply-changes__stage"
            :class="`apply-changes__stage--${stage.state}`"
          >
            <span class="apply-changes__label">
              {{
                t(`panel.schemaApply.stages.${stage.key}.${stage.state}`, {
                  percent: stage.percent ?? 0,
                })
              }}
            </span>
            <progress
              v-if="stage.state === 'active'"
              class="apply-changes__bar"
              :value="stage.percent ?? undefined"
              max="100"
              :aria-label="t(`panel.schemaApply.stages.${stage.key}.label`)"
            />
          </li>
        </ol>
        <p class="apply-changes__hint">{{ t('panel.schemaApply.keepOpen') }}</p>
        <footer class="apply-changes__actions">
          <AppButton
            v-if="current.state === 'checking'"
            variant="secondary"
            :busy="busy"
            @click="cancel"
          >
            {{ t('panel.schemaApply.cancel') }}
          </AppButton>
          <AppButton v-if="!running && message" @click="follow(current)">
            {{ t('panel.schemaApply.retry') }}
          </AppButton>
        </footer>
      </template>

      <template v-else-if="step === 'failed'">
        <p class="apply-changes__summary">{{ t('panel.schemaApply.failed') }}</p>
        <footer class="apply-changes__actions">
          <AppButton variant="secondary" @click="open = false">{{
            t('panel.common.close')
          }}</AppButton>
        </footer>
      </template>

      <template v-else-if="step === 'report' && current && report">
        <dl class="apply-changes__counts">
          <div v-for="item in counts" :key="item.key" class="apply-changes__count">
            <dt>{{ t(`panel.schemaChanges.${item.label}`, item.count) }}</dt>
            <dd>{{ n(item.count) }}</dd>
          </div>
        </dl>

        <p class="apply-changes__summary">
          {{ t('panel.schemaApply.checked', current.progress.processed) }}
        </p>
        <section
          v-if="migrations.length > 0"
          class="apply-changes__migrations"
          :aria-label="t('panel.schemaApply.migrationsTitle')"
        >
          <h3 class="apply-changes__heading">{{ t('panel.schemaApply.migrationsTitle') }}</h3>
          <div
            v-for="entry in migrations"
            :key="entry.migration.id"
            class="apply-changes__migration"
          >
            <strong>{{ migrationTitle(entry.migration, translate) }}</strong>
            <div v-for="item in entry.steps" :key="item.key" class="apply-changes__step">
              <span v-if="entry.steps.length > 1">{{
                describeMigrationStep(item.step, translate)
              }}</span>
              <ul v-if="item.rows.length > 0" class="apply-changes__outcomes">
                <li
                  v-for="row in item.rows"
                  :key="row.key"
                  class="apply-changes__outcome"
                  :class="`apply-changes__outcome--${row.key}`"
                  :role="row.key === 'conflicts' ? 'alert' : undefined"
                >
                  {{
                    t(`panel.schemaApply.migrationOutcomes.${row.key}`, { n: row.count }, row.count)
                  }}
                  <span
                    v-if="row.key !== 'kept' && rowLinks(row, item.examples).length > 0"
                    class="apply-changes__samples"
                  >
                    <a
                      v-for="id in rowLinks(row, item.examples)"
                      :key="id"
                      :href="recordHref(item.step.model.apiKey, id)"
                      :aria-label="t('panel.conversion.openRecord', { name: recordName(id) })"
                      target="_blank"
                      rel="noopener"
                      >{{ recordName(id) }}</a
                    >
                  </span>
                </li>
              </ul>
              <small v-else class="apply-changes__hint">
                {{ t('panel.schemaApply.migrationNoRecords') }}
              </small>
              <ValueExamples
                v-if="item.examples.length > 0"
                class="apply-changes__examples"
                :examples="item.examples"
                :href="(id) => recordHref(item.step.model.apiKey, id)"
                :name="recordName"
              />
            </div>
          </div>
          <p v-if="clashing" class="apply-changes__error">
            {{ t('panel.schemaApply.migrationConflicts') }}
          </p>
        </section>
        <section
          v-if="seeders.length > 0"
          class="apply-changes__migrations"
          :aria-label="t('panel.schemaApply.seedersTitle')"
        >
          <h3 class="apply-changes__heading">{{ t('panel.schemaApply.seedersTitle') }}</h3>
          <p class="apply-changes__hint">
            {{ t('panel.schemaApply.seedersText', { n: seeders.length }, seeders.length) }}
          </p>
          <ul class="apply-changes__outcomes">
            <li v-for="seeder in seeders" :key="seeder.id">
              {{ seeder.title || t('panel.schemaChanges.seederUntitled') }}
              <small
                >·
                {{
                  t(`panel.schemaChanges.seederCreated.${seeder.status}`, {
                    model: seeder.model?.label ?? t('panel.schemaChanges.seederNoModel'),
                  })
                }}</small
              >
            </li>
          </ul>
        </section>
        <ul v-if="invalidModels.length > 0" class="apply-changes__invalid">
          <li v-for="model in invalidModels" :key="model.id" class="apply-changes__model">
            <strong>{{
              t('panel.schemaApply.invalid', { n: model.count, model: model.label }, model.count)
            }}</strong>
            <small>
              {{
                t('panel.schemaApply.invalidFields', { fields: invalidFields(model).join(', ') })
              }}
            </small>
          </li>
        </ul>
        <p v-else-if="report.duplicates.length === 0" class="apply-changes__hint">
          {{ t('panel.schemaApply.allValid') }}
        </p>
        <ul v-if="report.duplicates.length > 0" class="apply-changes__invalid">
          <li
            v-for="duplicate in report.duplicates"
            :key="`${duplicate.modelId}-${duplicate.field}`"
            class="apply-changes__model"
          >
            <strong>{{ t('panel.schemaApply.duplicates', duplicate) }}</strong>
            <small>{{ t('panel.schemaApply.duplicatesHint') }}</small>
          </li>
        </ul>

        <section class="apply-changes__backup" :aria-label="t('panel.schemaApply.backupTitle')">
          <h3 class="apply-changes__heading">{{ t('panel.schemaApply.backupTitle') }}</h3>
          <p v-if="required" class="apply-changes__hint">
            {{ t('panel.schemaApply.backupRequired') }}
          </p>
          <template v-else>
            <label class="apply-changes__choice">
              <input v-model="withBackup" type="checkbox" :disabled="busy" />
              {{ t('panel.schemaApply.backupFirst') }}
            </label>
            <p class="apply-changes__hint">
              {{ t(withBackup ? 'panel.schemaApply.backupMade' : 'panel.schemaApply.backupNone') }}
            </p>
          </template>
        </section>

        <footer class="apply-changes__actions">
          <AppButton variant="secondary" :busy="busy" @click="cancel">
            {{ t('panel.schemaApply.cancel') }}
          </AppButton>
          <AppButton :busy="busy" :disabled="clashing" @click="apply">
            {{ t('panel.schemaApply.apply') }}
          </AppButton>
        </footer>
      </template>
    </div>
  </AppDialog>
  <ConfirmDialog
    v-model:open="confirming"
    :title="t('panel.schemaApply.productionTitle')"
    :action="t('panel.schemaApply.apply')"
    :type-to-confirm="typeName"
    :busy="busy"
    :error="message || undefined"
    @confirm="confirm"
  >
    <p>{{ t('panel.schemaApply.productionText') }}</p>
  </ConfirmDialog>
</template>

<style lang="scss" scoped>
.apply-changes {
  display: grid;
  gap: var(--space-m);

  &__progress {
    display: grid;
    gap: var(--space-xs);
  }

  &__label,
  &__summary {
    margin: 0;
    font-weight: 500;
  }

  &__bar {
    width: 100%;
    height: 0.5rem;
    overflow: hidden;
    appearance: none;
    background: var(--color-neutral-soft);
    border: 0;
    border-radius: 999px;

    &::-webkit-progress-bar {
      background: var(--color-neutral-soft);
    }

    &::-webkit-progress-value {
      background: var(--color-accent);
      border-radius: 999px;
    }

    &::-moz-progress-bar {
      background: var(--color-accent);
      border-radius: 999px;
    }
  }

  &__counts {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    margin: 0;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__count {
    display: flex;
    flex-direction: column-reverse;
    gap: 0.125rem;
    padding: var(--space-xs) var(--space-s);

    & + & {
      border-left: 1px solid var(--color-border);
    }

    dt {
      font-size: var(--text-s);
      color: var(--color-muted);
    }

    dd {
      margin: 0;
      font-size: var(--text-xl);
      font-weight: 600;
      font-variant-numeric: tabular-nums;
    }
  }

  &__invalid {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__model {
    display: grid;
    gap: 0.125rem;
    padding: var(--space-s);
    border: 1px solid var(--color-border);
    border-left: 3px solid var(--color-warning-fill);
    border-radius: var(--radius);

    small {
      font-size: var(--text-s);
      color: var(--color-muted);
    }
  }

  &__migrations {
    display: grid;
    gap: var(--space-xs);
  }

  &__migration {
    display: grid;
    gap: var(--space-2xs);
    padding: var(--space-s);
    font-size: var(--text-s);
    border: 1px solid var(--color-border);
    border-left: 3px solid var(--color-accent);
    border-radius: var(--radius);
  }

  &__step {
    display: grid;
    gap: 0.125rem;
  }

  &__outcomes {
    display: grid;
    gap: 0.125rem;
    margin: 0;
    padding-left: var(--space-m);
    color: var(--color-muted);
  }

  &__outcome {
    &--cleared,
    &--conflicts,
    &--deleted {
      color: var(--color-danger);
    }
  }

  &__samples {
    display: inline-flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-xs);
    margin-left: var(--space-2xs);
  }

  &__examples {
    padding-left: var(--space-m);
  }

  &__stages {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__stage {
    display: grid;
    gap: var(--space-2xs);

    &--waiting {
      color: var(--color-muted);
    }

    &--done {
      color: var(--color-accent-text);
    }
  }

  &__backup {
    display: grid;
    gap: var(--space-xs);
  }

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__choice {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;

    :first-child:not(:last-child) {
      margin-right: auto;
    }
  }
}
</style>
