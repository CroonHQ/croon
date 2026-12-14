<script setup lang="ts">
import { Info, TriangleAlert } from '@lucide/vue'
import { computed, onMounted, ref, watch } from 'vue'
import { I18nT, useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { SAMPLES_QUERY } from '../content/recordFilters'
import { useProject } from '../project/useProject'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import {
  canRemoveExample,
  convertSamples,
  createdCounts,
  editedSamples,
  DEFAULT_SAMPLE_COUNT,
  EVERY_MODEL,
  exampleBlockers,
  exampleNeedsName,
  generatableModels,
  generateInput,
  generateSamples,
  generateTargets,
  hasUnpublishedSamples,
  listLabels,
  MAX_SAMPLE_COUNT,
  normalizeCount,
  removeExample,
  removeSamples,
  type SampleConversion,
  sampleProblem,
  sampleRows,
  singletonFilled,
  totalSamples,
  unfilledLines,
  type ExampleDeletion,
  type ExampleStatus,
  type SampleDeletion,
  type SampleGeneration,
  type SampleList,
  type SampleRow,
  type UnfilledField,
} from '../samples/samples'
import { useToasts } from '../toasts'

/**
 * Schema › Sample content: made-up records to try a site with. One form
 * makes them (how many, in which model or in every one, published or as
 * drafts); each collection and singleton shows how many sample records it
 * has, linked to the list that shows only those, and removes its own or
 * converts them into real content, which
 * removing then leaves; doing either to them all is one action too, and
 * removing records also deletes the sample files of the media library
 * nothing uses any more, which the screen counts. Records a generated one
 * links to may be made as well, and fields no value could be made for are
 * listed until the next attempt.
 * Samples are made in development only; removal stays everywhere, where it
 * takes the ones nobody edited, as an edited sample is no longer one. An
 * installation that started with the example project lists it too, to
 * remove it whole: its models, every record of them, and its images. The
 * server decides what may happen; this only offers it.
 */
const SKELETON_ROWS = 3

const { t, te, n, locale } = useI18n()
const schema = useSchema()
const project = useProject()
const session = useSession()
const toasts = useToasts()

const list = ref<SampleList>({
  available: true,
  models: [],
  linked: 0,
  assets: 0,
  unusedAssets: 0,
})
/** The example project, or null when this installation has none or the person cannot see it. */
const example = ref<ExampleStatus | null>(null)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const publish = ref(true)
/** The number box as typed (`''` while empty), and the count it stands for, 1 to 50. */
const typedCount = ref<number | ''>(DEFAULT_SAMPLE_COUNT)
const count = computed(() => normalizeCount(typedCount.value))
/** The model the form generates in: a model's ID, or `EVERY_MODEL`. */
const target = ref(EVERY_MODEL)
/** Singletons the server said already have their record. */
const filled = ref<ReadonlySet<string>>(new Set())
/** The call under way (one a model) out of how many; null while nothing is being generated. */
const progress = ref<{ current: number; total: number } | null>(null)
const unfilled = ref<UnfilledField[]>([])
const message = ref('')
const removal = ref<{
  modelId: string | null
  label: string
  count: number
  edited: number
  linked: number
} | null>(null)
const removing = ref(false)
const removalOpen = computed({
  get: () => removal.value !== null,
  set: (open) => {
    if (!open) removal.value = null
  },
})
const conversion = ref<{ modelId: string | null; label: string; count: number } | null>(null)
const converting = ref(false)
const conversionOpen = computed({
  get: () => conversion.value !== null,
  set: (open) => {
    if (!open) conversion.value = null
  },
})
const exampleOpen = ref(false)
const removingExample = ref(false)

const rows = computed(() => sampleRows(schema.contentModels.value, list.value))
const total = computed(() => totalSamples(rows.value))
// The server refuses a model outside the person's content scope, so the form never offers one.
const generatable = computed(() =>
  generatableModels(
    rows.value,
    filled.value,
    (model) =>
      session.canContent(model.id, 'create') &&
      (!publish.value || session.canContent(model.id, 'publish')),
  ),
)
const targets = computed(() => generateTargets(generatable.value, target.value))
/** Whether the choice is one singleton, which gets its one record, so the count does not apply. */
const singleRecord = computed(
  () => target.value !== EVERY_MODEL && targets.value.every((model) => model.kind === 'singleton'),
)
/** Whether singletons among every model get their one record whatever the count says. */
const singletonsIncluded = computed(
  () => target.value === EVERY_MODEL && targets.value.some((model) => model.kind === 'singleton'),
)
const busy = computed(
  () => progress.value !== null || removing.value || converting.value || removingExample.value,
)
const exampleBlocked = computed(() => example.value !== null && !canRemoveExample(example.value))
const exampleBlockerItems = computed(() => (example.value ? exampleBlockers(example.value) : []))
const exampleModels = computed(() =>
  listLabels(example.value?.models.map((model) => model.label) ?? [], locale.value),
)
/** What the person types to remove it, when records someone wrote go with it. */
const exampleName = computed(() =>
  example.value && exampleNeedsName(example.value) ? project.brand.value.name : undefined,
)
const unfilledItems = computed(() => unfilledLines(unfilled.value, schema.modelById))

// A model that leaves the choice (a singleton that got its record, a deleted model) gives way to every model.
watch(targets, (models) => {
  if (models.length === 0) target.value = EVERY_MODEL
})

/** Where a model's samples are seen: its list with only them, or a singleton's one record. */
function samplesPage(model: Model): RouteLocationRaw {
  return {
    name: 'records',
    params: { model: model.apiKey },
    query: model.kind === 'singleton' ? {} : SAMPLES_QUERY,
  }
}

/** Shows the count the form will send once the person leaves the box. */
function settleCount(): void {
  typedCount.value = count.value
}

/** The sentence for a refusal or an invalid value, in the screen's words. */
function problemMessage(error: unknown): string {
  const problem = sampleProblem(error)

  if (problem.kind === 'reason') {
    return te(`panel.samples.reasons.${problem.reason}`)
      ? t(`panel.samples.reasons.${problem.reason}`)
      : t('panel.errors.unexpected')
  }

  if (problem.kind === 'fields') {
    const fields = problem.errors.map(([field, code]) =>
      te(`panel.errors.${code}`) ? `${field}: ${t(`panel.errors.${code}`)}` : field,
    )

    return t('panel.samples.reasons.invalid', { fields: fields.join(', ') })
  }

  return t('panel.errors.unexpected')
}

async function load(): Promise<void> {
  // Not everyone who may remove samples sees the example project: without it, there is no section.
  const exampleLoading = operation<ExampleStatus>('example.get').catch(() => null)

  try {
    list.value = await operation<SampleList>('samples.list')
    example.value = await exampleLoading
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

/** Generates in the model chosen, or in each one in turn, then says what was made and where it stopped. */
async function generate(): Promise<void> {
  const models = targets.value
  const every = target.value === EVERY_MODEL

  if (models.length === 0) return

  progress.value = { current: 0, total: models.length }
  message.value = ''
  unfilled.value = []

  const run = await generateSamples(models, (model) => {
    if (progress.value) progress.value.current++

    return operation<SampleGeneration>(
      'samples.generate',
      generateInput(model, count.value, publish.value),
    )
  })

  progress.value = null
  filled.value = new Set([...filled.value, ...run.filled])
  unfilled.value = run.unfilled

  // Made in one model, the toast also says how many belong to models it links to.
  const made = createdCounts(run, every ? '' : (models[0]?.id ?? ''))

  if (made.total > 0 || (run.failure === null && run.filled.length === 0)) {
    toasts.show(
      t(
        !every && made.others > 0 ? 'panel.samples.createdWithOthers' : 'panel.samples.created',
        { count: made.total, others: made.others },
        made.total,
      ),
    )
  }

  if (run.failure) {
    message.value = every
      ? t('panel.samples.stoppedAt', {
          model: run.failure.model.label,
          reason: problemMessage(run.failure.error),
        })
      : problemMessage(run.failure.error)
  } else if (made.total === 0 && run.filled.length > 0) {
    message.value = t('panel.samples.reasons.singleton_exists')
  }

  await load()
}

function askConversion(modelId: string | null, label: string, count: number): void {
  conversion.value = { modelId, label, count }
}

async function convert(): Promise<void> {
  const current = conversion.value

  if (!current) return

  converting.value = true
  message.value = ''

  try {
    const converted = await convertSamples(current.modelId, (input) =>
      operation<SampleConversion>('samples.keepAll', input),
    )

    if (converted > 0) toasts.show(t('panel.samples.converted', { count: converted }, converted))
  } catch (error) {
    message.value = problemMessage(error)
  } finally {
    converting.value = false
    conversion.value = null
  }

  await load()
}

function askRemoval(row: SampleRow | null): void {
  removal.value = row
    ? {
        modelId: row.model.id,
        label: row.model.label,
        count: row.samples,
        edited: row.edited,
        linked: row.linked,
      }
    : {
        modelId: null,
        label: '',
        count: total.value,
        edited: editedSamples(rows.value),
        linked: list.value.linked,
      }
}

/** What goes, as the question the dialog opens with: "Delete 7 sample records of Clients?". */
const removalTitle = computed(() => {
  const { modelId = null, label = '', count = 0 } = removal.value ?? {}

  if (count === 0) {
    return t(
      'panel.samples.removeFilesTitle',
      { count: n(list.value.unusedAssets) },
      list.value.unusedAssets,
    )
  }

  return t(
    modelId === null ? 'panel.samples.removeAllTitle' : 'panel.samples.removeTitle',
    { count: n(count), model: label },
    count,
  )
})

async function remove(): Promise<void> {
  const current = removal.value

  if (!current) return

  removing.value = true
  message.value = ''

  try {
    const removed = await removeSamples(current.modelId, (input) =>
      operation<SampleDeletion>('samples.delete', input),
    )

    if (removed.records > 0 || removed.assets === 0) {
      toasts.show(t('panel.samples.removed', { count: removed.records }, removed.records))
    }

    if (removed.assets > 0) {
      toasts.show(t('panel.samples.removedFiles', { count: removed.assets }, removed.assets))
    }
  } catch (error) {
    message.value = problemMessage(error)
  } finally {
    removing.value = false
    removal.value = null
  }

  await load()
}

/** How many models, records, or images of the example project, in the screen's words. */
function exampleCount(kind: 'models' | 'records' | 'assets', count: number): string {
  return t(`panel.samples.example.${kind}`, { count: n(count) }, count)
}

async function removeTheExample(): Promise<void> {
  removingExample.value = true
  message.value = ''

  try {
    const removed = await removeExample(exampleName.value ?? null, (input) =>
      operation<ExampleDeletion>('example.remove', input),
    )

    if (removed.done) {
      toasts.show(
        t('panel.samples.example.removed', {
          models: exampleCount('models', removed.models),
          records: exampleCount('records', removed.records),
          assets: exampleCount('assets', removed.assets),
        }),
      )
    } else {
      message.value = t('panel.errors.unexpected')
    }
  } catch (error) {
    message.value = problemMessage(error)
  } finally {
    removingExample.value = false
    exampleOpen.value = false
  }

  // The models are gone: the sidebar, the menu, and the dashboard note follow the server.
  await Promise.all([schema.load().catch(() => undefined), project.load().catch(() => undefined)])
  await load()
}

onMounted(load)
</script>

<template>
  <PageColumn class="samples" :aria-busy="loadState === 'loading'">
    <PageHeader :title="t('panel.samples.title')" :description="t('panel.samples.intro')">
      <template v-if="loadState === 'ready' && (total > 0 || list.unusedAssets > 0)" #actions>
        <AppButton
          v-if="total > 0"
          variant="secondary"
          :disabled="busy"
          @click="askConversion(null, '', total)"
        >
          {{ t('panel.samples.convertAll') }}
        </AppButton>
        <AppButton variant="secondary" :disabled="busy" @click="askRemoval(null)">
          {{ t('panel.samples.removeAll') }}
        </AppButton>
      </template>
    </PageHeader>

    <div class="samples__body">
      <p v-if="loadState === 'failed'" class="samples__error" role="alert">
        {{ t('panel.samples.loadFailed') }}
      </p>
      <ul v-else-if="loadState === 'loading'" class="samples__list">
        <template v-if="showSkeleton">
          <li v-for="row in SKELETON_ROWS" :key="row" class="samples__row">
            <AppSkeleton height="2.5rem" />
          </li>
        </template>
      </ul>
      <template v-else>
        <AppNotice v-if="!list.available" :icon="Info">
          {{ t('panel.samples.developmentOnly') }}
        </AppNotice>
        <form
          v-else-if="generatable.length > 0"
          class="samples__generate"
          :aria-label="t('panel.samples.generateTitle')"
          @submit.prevent="generate"
        >
          <div class="samples__line">
            <I18nT
              keypath="panel.samples.generateLine"
              :plural="singleRecord ? 1 : count"
              tag="span"
              class="samples__sentence"
            >
              <template #count>
                <label class="visually-hidden" for="samples-count">
                  {{ t('panel.samples.countLabel') }}
                </label>
                <input
                  v-if="singleRecord"
                  id="samples-count"
                  class="samples__number"
                  type="number"
                  value="1"
                  disabled
                />
                <input
                  v-else
                  id="samples-count"
                  v-model.number="typedCount"
                  class="samples__number"
                  type="number"
                  min="1"
                  :max="MAX_SAMPLE_COUNT"
                  step="1"
                  inputmode="numeric"
                  :disabled="busy"
                  @change="settleCount"
                />
              </template>
              <template #model>
                <label class="visually-hidden" for="samples-model">
                  {{ t('panel.samples.modelLabel') }}
                </label>
                <select
                  id="samples-model"
                  v-model="target"
                  class="samples__select"
                  :disabled="busy"
                >
                  <option :value="EVERY_MODEL">{{ t('panel.samples.everyModel') }}</option>
                  <option v-for="model in generatable" :key="model.id" :value="model.id">
                    {{ model.label }}
                  </option>
                </select>
              </template>
            </I18nT>
            <AppButton type="submit" :disabled="busy">
              {{
                progress === null
                  ? t('panel.samples.generate')
                  : progress.total > 1
                    ? t('panel.samples.generatingProgress', {
                        done: n(progress.current),
                        total: n(progress.total),
                      })
                    : t('panel.samples.generating')
              }}
            </AppButton>
          </div>
          <p v-if="singletonsIncluded" class="samples__hint">
            {{ t('panel.samples.singletonOne') }}
          </p>
          <label class="samples__publish">
            <input v-model="publish" type="checkbox" :disabled="busy" />
            {{ t('panel.samples.publish') }}
          </label>
        </form>

        <p v-if="message" class="samples__error" role="alert">{{ message }}</p>

        <AppNotice v-if="unfilled.length > 0" tone="warning" :icon="TriangleAlert">
          {{ t('panel.samples.unfilled') }}
          <template #details>
            <ul class="samples__unfilled">
              <li v-for="item in unfilledItems" :key="item.key">
                {{
                  t('panel.samples.unfilledField', {
                    model: item.model,
                    field: item.field,
                    reason: te(`panel.samples.unfilledReasons.${item.reason}`)
                      ? t(`panel.samples.unfilledReasons.${item.reason}`)
                      : item.reason,
                  })
                }}
              </li>
            </ul>
          </template>
        </AppNotice>

        <p v-if="rows.length === 0" class="samples__empty">{{ t('panel.samples.noModels') }}</p>
        <ul v-else class="samples__list">
          <li v-for="row in rows" :key="row.model.id" class="samples__row">
            <span class="samples__model">
              <AppIcon :icon="MODEL_KIND_ICONS[row.model.kind]" :size="16" />
              <span class="samples__label">{{ row.model.label }}</span>
            </span>
            <span class="samples__count">
              <component
                :is="row.samples > 0 ? RouterLink : 'span'"
                v-bind="row.samples > 0 ? { to: samplesPage(row.model) } : {}"
              >
                {{
                  t(
                    hasUnpublishedSamples(row)
                      ? 'panel.samples.countPublished'
                      : 'panel.samples.count',
                    { count: n(row.samples), published: n(row.published) },
                    row.samples,
                  )
                }}
              </component>
              <span v-if="row.edited > 0" class="samples__edited">
                {{ t('panel.samples.edited', { count: n(row.edited) }, row.edited) }}
              </span>
            </span>
            <span
              v-if="row.samples > 0 || (list.available && singletonFilled(row, filled))"
              class="samples__actions"
            >
              <span v-if="list.available && singletonFilled(row, filled)" class="samples__hint">
                {{ t('panel.samples.singletonFilled') }}
              </span>
              <AppButton
                v-if="row.samples > 0"
                variant="secondary"
                :disabled="busy"
                :aria-label="t('panel.samples.convertFor', { model: row.model.label })"
                @click="askConversion(row.model.id, row.model.label, row.samples)"
              >
                {{ t('panel.samples.convert') }}
              </AppButton>
              <AppButton
                v-if="row.samples > 0"
                variant="secondary"
                :disabled="busy"
                :aria-label="t('panel.samples.removeFor', { model: row.model.label })"
                @click="askRemoval(row)"
              >
                {{ t('panel.samples.remove') }}
              </AppButton>
            </span>
          </li>
        </ul>

        <p v-if="list.assets > 0" class="samples__files">
          {{ t('panel.samples.files', { count: n(list.assets) }, list.assets) }}
        </p>

        <section v-if="example?.installed" class="samples__example" aria-labelledby="example-title">
          <h2 id="example-title" class="samples__example-title">
            {{ t('panel.samples.example.title') }}
          </h2>
          <p class="samples__example-text">{{ t('panel.samples.example.intro') }}</p>
          <ul class="samples__example-list">
            <li>
              {{
                t('panel.samples.example.modelList', {
                  count: exampleCount('models', example.models.length),
                  labels: exampleModels,
                })
              }}
            </li>
            <li>{{ exampleCount('records', example.records) }}</li>
            <li>{{ exampleCount('assets', example.assets) }}</li>
          </ul>
          <p v-if="!example.allowed" class="samples__example-text" role="status">
            {{ t('panel.samples.example.notAllowed') }}
          </p>
          <p v-else-if="example.locked" class="samples__example-text" role="status">
            {{ t('panel.samples.example.locked') }}
          </p>
          <div v-if="exampleBlockerItems.length > 0" class="samples__example-text">
            <p class="samples__example-blocked">{{ t('panel.samples.example.blocked') }}</p>
            <ul class="samples__example-list">
              <li v-for="item in exampleBlockerItems" :key="item.key">
                {{ t('panel.samples.example.blocker', { model: item.model, field: item.field }) }}
              </li>
            </ul>
          </div>
          <div>
            <AppButton
              variant="secondary"
              :disabled="busy || exampleBlocked"
              @click="exampleOpen = true"
            >
              {{ t('panel.samples.example.remove') }}
            </AppButton>
          </div>
        </section>
      </template>
    </div>

    <ConfirmDialog
      v-model:open="removalOpen"
      :title="removalTitle"
      :action="
        t(
          (removal?.count ?? 0) > 0
            ? 'panel.samples.removeAction'
            : 'panel.samples.removeFilesAction',
        )
      "
      :busy="removing"
      @confirm="remove"
    >
      <AppNotice v-if="removal && removal.edited > 0" tone="warning" :icon="TriangleAlert">
        {{ t('panel.samples.removeEdited', { count: n(removal.edited) }, removal.edited) }}
      </AppNotice>
      <AppNotice v-if="removal && removal.linked > 0" tone="warning" :icon="TriangleAlert">
        {{ t('panel.samples.removeLinked', { count: n(removal.linked) }, removal.linked) }}
      </AppNotice>
      <p v-if="list.assets > 0 && (removal?.count ?? 0) > 0">
        {{ t('panel.samples.removeFiles') }}
      </p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="conversionOpen"
      :title="t('panel.samples.convertTitle')"
      :action="t('panel.samples.convertAction')"
      tone="neutral"
      :busy="converting"
      @confirm="convert"
    >
      <p>
        {{
          t(
            conversion?.modelId === null
              ? 'panel.samples.convertAllText'
              : 'panel.samples.convertText',
            { count: n(conversion?.count ?? 0), model: conversion?.label ?? '' },
            conversion?.count ?? 0,
          )
        }}
      </p>
      <p>{{ t('panel.samples.convertFiles') }}</p>
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="exampleOpen"
      :title="t('panel.samples.example.removeTitle')"
      :action="t('panel.samples.example.removeAction')"
      :type-to-confirm="exampleName"
      :busy="removingExample"
      @confirm="removeTheExample"
    >
      <template v-if="example">
        <p>
          {{
            t(
              'panel.samples.example.removeModels',
              { models: exampleModels },
              example.models.length,
            )
          }}
        </p>
        <p v-if="example.records > 0">
          {{
            t('panel.samples.example.removeRecords', { count: n(example.records) }, example.records)
          }}
        </p>
        <p v-if="example.assets > 0">
          {{
            t('panel.samples.example.removeAssets', { count: n(example.assets) }, example.assets)
          }}
        </p>
        <p v-if="example.changed > 0" class="samples__warning">
          {{
            t('panel.samples.example.removeChanged', { count: n(example.changed) }, example.changed)
          }}
        </p>
        <p v-if="example.edited > 0" class="samples__warning">
          {{ t('panel.samples.removeEdited', { count: n(example.edited) }, example.edited) }}
        </p>
        <p>{{ t('panel.confirm.permanent') }}</p>
      </template>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.samples {
  &__edited {
    display: block;
    color: var(--color-warning);
  }

  &__warning {
    margin-top: var(--space-s);
    font-weight: 600;
  }

  &__body {
    display: grid;
    gap: var(--space-m);
    padding: 0 0 var(--space-xl);
  }

  &__generate {
    display: grid;
    gap: var(--space-s);
    justify-items: start;
    padding: var(--space-m);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__line,
  &__sentence {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-s);
    align-items: center;
  }

  &__line {
    gap: var(--space-m);
  }

  &__select {
    @include text-control;
    @include select-chevron;

    width: auto;
    max-width: 100%;
  }

  &__generate &__hint {
    margin: 0;
  }

  &__publish {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__list {
    display: grid;
    gap: var(--space-s);
    padding: 0;
    margin: 0;
    list-style: none;
  }

  &__row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    gap: var(--space-m);
    align-items: center;
    padding: var(--space-s) var(--space-m);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__model {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-width: 0;
  }

  &__label {
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
  }

  &__count,
  &__hint,
  &__empty,
  &__files {
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__empty,
  &__files {
    margin: 0;
  }

  &__example {
    display: grid;
    gap: var(--space-s);
    justify-items: start;
    padding: var(--space-m);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__example-title {
    margin: 0;
    font-size: var(--text-m);
  }

  &__example-text,
  &__example-blocked {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__example-list {
    padding-left: var(--space-l);
    margin: 0;
    font-size: var(--text-s);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    justify-content: flex-end;
  }

  &__number {
    @include text-control;

    width: 4.5rem;
  }

  &__unfilled {
    padding-left: var(--space-l);
    margin: var(--space-xs) 0 0;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  @media (width <= 40rem) {
    &__row {
      grid-template-columns: minmax(0, 1fr);
    }

    &__actions {
      justify-content: flex-start;
    }
  }
}
</style>
