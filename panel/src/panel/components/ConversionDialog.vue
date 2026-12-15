<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import { useSession } from '../auth/session'
import { recordTitle } from '../content/recordTitle'
import type { EditorRecord } from '../content/types'
import {
  adjustmentMessages,
  changeOf,
  conversionEffect,
  createLoopGuard,
  initialTargetSettings,
  isTranslationChange,
  needsSettings,
  progressPercent,
  reportRows,
  runJob,
  sampleIds,
  targetVariants,
  type AdjustmentMessage,
  type ConversionJob,
  type ConversionTarget,
  type FieldChange,
  type ReportRow,
} from '../schema/conversion'
import { familyColor, variantOf, variantText, type FieldVariant } from '../schema/fieldVariants'
import { rowLinks } from '../schema/schemaApply'
import type { Field, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { SETTINGS_ERROR_KEYS } from '../schema/fieldDialog'
import { useFormErrors } from '../useFormErrors'
import FieldSettings from './FieldSettings.vue'
import FieldTypePicker from './FieldTypePicker.vue'
import ValueExamples from './ValueExamples.vue'

/**
 * Converts `field` to another type: choose one of the types the server
 * offers for it, each saying what it does to existing values, then its
 * settings where it has some, then check what the conversion does to each
 * record, read the report, and confirm. The report says what the field is
 * and becomes, counts the records whose values are kept, rewritten, or
 * cleared, names some by their titles with the value before and after of
 * the first ones rewritten (when the person may read the model's records),
 * and says what confirming does: converts here now, travels to other
 * installations as a migration, makes no backup, and cannot be undone. With
 * `translate`, it turns the field's translation on or off instead: turning
 * it off asks which language's values to keep, turning it on whether to
 * copy the shared value to every language. Checking and converting run
 * batch by batch while the dialog is open, one loop at a time; closing it
 * pauses the job, and opening it again with `job` resumes it. A check that
 * records changed after is made again on request. Every change of the job
 * is emitted, so the builder can show it.
 */
const props = defineProps<{
  model: Model
  field?: Field
  job?: ConversionJob | null
  /** Turn the field's translation on or off rather than change its type. */
  translate?: boolean
}>()

const emit = defineEmits<{ job: [job: ConversionJob] }>()
const open = defineModel<boolean>('open', { required: true })

const { t, te } = useI18n()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const toasts = useToasts()
const { message, errors, capture, clear, fieldError } = useFormErrors(
  // Each step shows only its own inputs.
  (key) =>
    (step.value === 'translation' && (key === 'fromLocale' || key === 'localized')) ||
    (step.value === 'settings' && target.value !== null && SETTINGS_ERROR_KEYS.includes(key)),
)
const loops = createLoopGuard()

type Step = 'loading' | 'target' | 'settings' | 'translation' | 'running' | 'report' | 'failed'

const step = ref<Step>('loading')
const variants = ref<FieldVariant[]>([])
const target = ref<FieldVariant | null>(null)
const settings = ref<Record<string, unknown>>({})
const current = ref<ConversionJob | null>(null)
const busy = ref(false)
/** True while batches are being run, so nothing starts a second loop. */
const running = ref(false)
/** Titles of the sampled records, by ID, once loaded. */
const titles = ref<Record<string, string>>({})
/** The API name of each sampled record's model, by ID: a block's records are those that hold it. */
const sampleModels = ref<Record<string, string>>({})
/** Picks the texts that speak of the records holding a block, which has none of its own. */
const blockSuffix = computed(() => (props.model.kind === 'block' ? 'Block' : ''))
/** Prefix of the ids that tie each copy option to its description. */
const idPrefix = useId()
/** Turning translation off: the language whose values stay. */
const fromLocale = ref('')
/** Turning translation on: whether the shared value goes to every language. */
const copyToAll = ref(false)

/** The field being converted, as the schema has it now. */
const source = computed<Field | undefined>(() => {
  const id = props.field?.id ?? current.value?.input.fieldId

  return props.model.fields.find((field) => field.id === id) ?? current.value?.input.from
})
const fromVariant = computed(() =>
  source.value ? variantOf(source.value.type, source.value.settings) : null,
)
const translation = computed(() =>
  current.value ? isTranslationChange(current.value.input) : props.translate === true,
)
/** Whether the field becomes translated (when its translation changes). */
const toTranslated = computed(() => {
  const input = current.value?.input

  return input && isTranslationChange(input) ? input.localized : source.value?.localized !== true
})
const locales = computed(() => schema.schema.value?.locales ?? [])
const primaryLocale = computed(() => schema.localeCodes.value[0] ?? 'en')
/** The language a translation change keeps or fills, by name. */
const languageName = computed(() => {
  const input = current.value?.input
  const code =
    input && isTranslationChange(input) && input.fromLocale
      ? input.fromLocale
      : toTranslated.value
        ? primaryLocale.value
        : fromLocale.value

  return locales.value.find((item) => item.code === code)?.name ?? code
})
const toVariant = computed(() => {
  const input = current.value?.input

  if (!input) return target.value

  return isTranslationChange(input) ? null : variantOf(input.type, input.settings)
})
/** What the chosen conversion does to existing values, and the same as a sentence. */
const effect = computed(() =>
  fromVariant.value && toVariant.value
    ? conversionEffect(fromVariant.value, toVariant.value)
    : null,
)
const effectText = computed(() =>
  effect.value ? t(`panel.conversion.effects.${effect.value}`) : '',
)
/** Under each type offered, what converting to it does to existing values. */
const notes = computed<Record<string, string>>(() => {
  const from = fromVariant.value

  if (!from) return {}

  return Object.fromEntries(
    variants.value.map((variant) => [
      variant.name,
      t(`panel.conversion.effects.${conversionEffect(from, variant)}`),
    ]),
  )
})
/** The confirming button, naming what it does. */
const confirmLabel = computed(() => {
  if (translation.value) {
    return t(`panel.conversion.translation.${toTranslated.value ? 'confirmOn' : 'confirmOff'}`)
  }

  return toVariant.value
    ? t('panel.conversion.confirmTo', { type: t(variantText(toVariant.value, 'label')) })
    : t('panel.conversion.confirm')
})
/** The two ways of turning translation on: the value stays in the primary language, or is copied. */
const copyOptions = computed(() => [
  {
    key: 'primary',
    copies: false,
    label: t('panel.conversion.translation.keepPrimary', { language: languageName.value }),
    hint: t('panel.conversion.translation.keepPrimaryHint'),
  },
  {
    key: 'all',
    copies: true,
    label: t('panel.conversion.translation.copyToAll'),
    hint: t('panel.conversion.translation.copyToAllHint'),
  },
])
/** Whether turning translation on copies the value to every language: as checked, or as chosen. */
const copies = computed(() => {
  const input = current.value?.input

  return input && isTranslationChange(input) ? input.copyToAll === true : copyToAll.value
})
/**
 * Turning translation on for a required field without copying its value
 * leaves the other public languages empty: records need them filled before
 * they are published again.
 */
const requiredWarning = computed(() => {
  const publicLocales = locales.value.filter((item) => item.status === 'public')

  return (
    translation.value &&
    toTranslated.value &&
    source.value?.required === true &&
    !copies.value &&
    publicLocales.length > 1
  )
})
const otherFields = computed(() =>
  props.model.fields.filter((field) => field.id !== source.value?.id),
)
const percent = computed(() => (current.value ? progressPercent(current.value) : 0))
const rows = computed(() => (current.value ? reportRows(current.value.report) : []))
const conflicts = computed(() => current.value?.report.uniqueConflicts ?? { count: 0, samples: [] })
const invalid = computed(() => current.value?.report.invalid ?? { count: 0, samples: [] })
/** Whether converting rewrites or empties a value, which cannot be brought back. */
const losesValues = computed(() => rows.value.some((row) => row.outcome !== 'kept'))
const stale = computed(() => current.value?.stale === true)
const adjustments = computed(() =>
  adjustmentMessages(current.value?.report.schema, props.model.fields),
)
const description = computed(() => {
  if (translation.value) {
    return toTranslated.value
      ? t('panel.conversion.translation.toTranslated')
      : t('panel.conversion.translation.toShared')
  }

  if (fromVariant.value && toVariant.value) {
    return t('panel.conversion.fromTo', {
      from: t(variantText(fromVariant.value, 'label')),
      to: t(variantText(toVariant.value, 'label')),
    })
  }

  return fromVariant.value
    ? t('panel.conversion.chooseType', { type: t(variantText(fromVariant.value, 'label')) })
    : ''
})
/** Message keys of the report's outcomes, which say other things for a translation change. */
const outcomeKeys = computed(() =>
  translation.value
    ? {
        outcomes: 'panel.conversion.translation.outcomes',
        hints: `panel.conversion.translation.${toTranslated.value ? 'onHints' : 'offHints'}`,
      }
    : { outcomes: 'panel.conversion.outcomes', hints: 'panel.conversion.outcomeHints' },
)
/**
 * The hint under an outcome of the report. A value kept while turning
 * translation on stays in the primary language or goes to every language,
 * as chosen. In a type change, a kept value has no hint, and a rewritten
 * one says how it is rewritten, or that it may lose something when only
 * the check knows how (a conversion a package added). A rewritten or
 * cleared value asks to open a record only when the row links records its
 * examples leave out.
 */
function outcomeHint(row: ReportRow): string {
  const { outcome } = row

  if (!translation.value && outcome === 'kept') return ''

  const key =
    translation.value && toTranslated.value && outcome === 'kept'
      ? `panel.conversion.translation.onHints.${copies.value ? 'keptAll' : 'keptPrimary'}`
      : `${outcomeKeys.value.hints}.${outcome}`
  const hint =
    !translation.value && outcome === 'changed' && effect.value && effect.value !== 'checked'
      ? effectText.value
      : t(key, { language: languageName.value })

  if (translation.value || outcome === 'kept' || rowLinks(row, row.examples).length === 0) {
    return hint
  }

  return `${hint} ${t(`panel.conversion.outcomeOpen.${outcome}`)}`
}

watch(open, async (isOpen) => {
  // Closing or opening again ends any loop still waiting for a reply.
  loops.stop()
  running.value = false

  if (!isOpen) return

  clear()
  busy.value = false
  target.value = null
  titles.value = {}
  sampleModels.value = {}
  current.value = props.job ?? null
  fromLocale.value = primaryLocale.value
  copyToAll.value = false

  if (current.value) {
    await follow(current.value)

    return
  }

  if (props.translate) {
    step.value = 'translation'

    return
  }

  step.value = 'loading'

  try {
    const { targets } = await operation<{ targets: ConversionTarget[] }>('fields.conversions', {
      modelId: props.model.id,
      id: props.field?.id,
    })
    variants.value = targetVariants(targets)
  } catch (error) {
    capture(error)
  }

  step.value = 'target'
})

function choose(variant: FieldVariant): void {
  if (!source.value) return

  clear()
  target.value = variant
  settings.value = initialTargetSettings(variant, source.value)

  if (needsSettings(variant)) step.value = 'settings'
  else void check()
}

/** Starts the check of the chosen conversion; invalid settings show next to their controls. */
async function check(): Promise<void> {
  if (!target.value || !source.value) return

  await start(source.value.id, { type: target.value.type, settings: settings.value })
}

/** Starts the check of turning the field's translation on or off. */
async function checkTranslation(): Promise<void> {
  if (!source.value) return

  await start(
    source.value.id,
    toTranslated.value
      ? { localized: true, copyToAll: copyToAll.value }
      : { localized: false, fromLocale: fromLocale.value },
  )
}

async function start(fieldId: string, change: FieldChange): Promise<void> {
  busy.value = true
  clear()

  try {
    const { job } = await operation<{ job: ConversionJob }>('fields.convert', {
      modelId: props.model.id,
      id: fieldId,
      ...change,
    })
    busy.value = false
    await follow(job)
  } catch (error) {
    capture(error)
    if (Object.keys(errors.value).some((key) => key.startsWith('settings'))) step.value = 'settings'
  } finally {
    busy.value = false
  }
}

/** Cancels a stale check and checks the same conversion again. */
async function checkAgain(): Promise<void> {
  const job = current.value

  if (!job) return

  busy.value = true
  clear()

  try {
    emit('job', (await operation<{ job: ConversionJob }>('jobs.cancel', { id: job.id })).job)
  } catch (error) {
    capture(error)
    busy.value = false

    return
  }

  await start(job.input.fieldId, changeOf(job))
}

/**
 * Shows a job and runs it while it runs and the dialog stays open: the
 * report once checked, a toast and the new schema once converted. Starting
 * it stops any loop before, so one dialog never runs two.
 */
async function follow(job: ConversionJob): Promise<void> {
  const stopped = loops.start()

  current.value = job
  step.value = stepOf(job)
  emit('job', job)
  running.value = true
  message.value = ''

  try {
    const last = await runJob(
      job,
      async (id) => (await operation<{ job: ConversionJob }>('jobs.run', { id })).job,
      (seen) => {
        current.value = seen
        emit('job', seen)
      },
      () => stopped() || !open.value,
    )

    if (stopped()) return

    step.value = stepOf(last)

    if (last.error !== null) {
      message.value = reason(last.error)
    } else if (last.state === 'checked') {
      await loadTitles(last)
    } else if (last.state === 'done') {
      await finish()
    }
  } catch (error) {
    if (!stopped()) capture(error)
  } finally {
    if (!stopped()) running.value = false
  }
}

function stepOf(job: ConversionJob): Step {
  if (job.state === 'checked') return 'report'
  if (job.state === 'failed') return 'failed'

  return 'running'
}

function reason(code: string): string {
  return te(`panel.reasons.${code}`) ? t(`panel.reasons.${code}`) : t('panel.errors.unexpected')
}

/**
 * Names the sampled records as the record list does, looking for them in
 * each model the conversion goes through; their IDs stay the fallback.
 */
async function loadTitles(job: ConversionJob): Promise<void> {
  const ids = sampleIds(job.report)
  const models = (job.report.models ?? [props.model.id])
    .map((id) =>
      id === props.model.id
        ? props.model
        : schema.schema.value?.models.find((model) => model.id === id),
    )
    .filter((model): model is Model => model !== undefined)

  if (ids.length === 0) return

  const primary = schema.localeCodes.value[0] ?? 'en'
  const lists = await Promise.allSettled(
    models.map(async (model) => {
      const { records } = await operation<{ records: EditorRecord[] }>('records.list', {
        modelId: model.id,
        ids,
        limit: 100,
      })

      return records.map((record) => ({ record, model }))
    }),
  )
  // A model whose records cannot be read leaves its samples showing their IDs.
  const found = lists.flatMap((list) => (list.status === 'fulfilled' ? list.value : []))

  titles.value = Object.fromEntries(
    found.map(({ record, model }) => [record.id, recordTitle(record, model, primary)]),
  )
  sampleModels.value = Object.fromEntries(
    found.map(({ record, model }) => [record.id, model.apiKey]),
  )
}

function sampleLabel(id: string): string {
  return titles.value[id] || id.slice(-8)
}

/** Reads the job again, so a check outdated meanwhile shows as such. */
async function refresh(): Promise<void> {
  if (!current.value) return

  try {
    current.value = (
      await operation<{ job: ConversionJob }>('jobs.get', { id: current.value.id })
    ).job
  } catch {
    // The error already shown says enough.
  }
}

async function finish(): Promise<void> {
  open.value = false

  try {
    await schema.load()
    toasts.show(t('panel.toasts.fieldConverted', { name: source.value?.label ?? '' }))
  } catch {
    toasts.show(t('panel.toasts.fieldNotRefreshed'), 'error')
  }
}

async function confirm(): Promise<void> {
  if (!current.value) return

  busy.value = true
  clear()

  try {
    const { job } = await operation<{ job: ConversionJob }>('jobs.confirm', {
      id: current.value.id,
    })
    busy.value = false
    await follow(job)
  } catch (error) {
    capture(error)
    await refresh()
  } finally {
    busy.value = false
  }
}

/** Cancels a job that has not started converting, then closes. */
async function cancel(): Promise<void> {
  const job = current.value

  if (!job || (job.state !== 'checking' && job.state !== 'checked')) {
    open.value = false

    return
  }

  loops.stop()
  busy.value = true

  try {
    emit('job', (await operation<{ job: ConversionJob }>('jobs.cancel', { id: job.id })).job)
    open.value = false
  } catch (error) {
    capture(error)
  } finally {
    busy.value = false
  }
}

function adjustmentText(adjustment: AdjustmentMessage): string {
  const values = { ...adjustment.values }

  if (adjustment.key === 'validation' && values.name) {
    values.name = t(`panel.conversion.validationNames.${values.name}`)
  }

  if (adjustment.key === 'editor' && values.from && values.to) {
    values.from = t(`panel.presentation.editors.${values.from}`)
    values.to = t(`panel.presentation.editors.${values.to}`)
  }

  return t(`panel.conversion.adjustments.${adjustment.key}`, values)
}

function recordHref(id: string): string {
  const model = sampleModels.value[id] ?? props.model.apiKey

  return router.resolve({ name: 'record', params: { model, id } }).href
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="
      t(
        translation
          ? `panel.conversion.translation.${toTranslated ? 'titleOn' : 'titleOff'}`
          : 'panel.conversion.title',
        { name: source?.label ?? '' },
      )
    "
    :description="description"
  >
    <div class="conversion">
      <p v-if="message" class="conversion__error" role="alert">{{ message }}</p>

      <p v-if="step === 'loading'" class="conversion__hint">{{ t('panel.conversion.loading') }}</p>

      <template v-else-if="step === 'target'">
        <p v-if="variants.length === 0 && !message" class="conversion__hint">
          {{ t('panel.conversion.none') }}
        </p>
        <template v-else-if="variants.length > 0">
          <FieldTypePicker :variants="variants" :notes="notes" @choose="choose" />
          <p class="conversion__hint">{{ t('panel.conversion.checkFirst') }}</p>
        </template>
        <footer class="conversion__actions">
          <AppButton variant="secondary" @click="open = false">{{
            t('panel.common.close')
          }}</AppButton>
        </footer>
      </template>

      <form
        v-else-if="step === 'settings' && target"
        class="conversion__form"
        novalidate
        @submit.prevent="check"
      >
        <p class="conversion__variant">
          <span
            class="conversion__variant-icon"
            :class="`conversion__variant-icon--${familyColor(target)}`"
          >
            <AppIcon :icon="target.icon" :size="15" />
          </span>
          <span>
            <strong>{{ t(variantText(target, 'label')) }}</strong>
            <small>{{ effectText }}</small>
          </span>
        </p>
        <FieldSettings
          v-model="settings"
          :type="target.type"
          :fields="otherFields"
          :field-error="fieldError"
        />
        <footer class="conversion__actions">
          <AppButton variant="secondary" @click="step = 'target'">{{
            t('panel.common.back')
          }}</AppButton>
          <AppButton type="submit" :busy="busy">{{ t('panel.conversion.check') }}</AppButton>
        </footer>
      </form>

      <form
        v-else-if="step === 'translation' && source"
        class="conversion__form"
        novalidate
        @submit.prevent="checkTranslation"
      >
        <fieldset v-if="!toTranslated" class="conversion__choices">
          <legend class="conversion__heading">
            {{ t('panel.conversion.translation.keep') }}
          </legend>
          <label v-for="item in locales" :key="item.code" class="conversion__choice">
            <input v-model="fromLocale" type="radio" name="from-locale" :value="item.code" />
            {{ item.name }}
            <small>{{ item.code }}</small>
          </label>
          <p class="conversion__hint">{{ t('panel.conversion.translation.keepHint') }}</p>
        </fieldset>
        <template v-else>
          <fieldset class="conversion__choices">
            <legend class="conversion__heading">
              {{ t('panel.conversion.translation.existing') }}
            </legend>
            <div
              v-for="option in copyOptions"
              :key="option.key"
              class="conversion__choice conversion__choice--described"
            >
              <input
                :id="`${idPrefix}-${option.key}`"
                v-model="copyToAll"
                type="radio"
                name="copy-to-all"
                :value="option.copies"
                :aria-describedby="`${idPrefix}-${option.key}-hint`"
              />
              <span>
                <label :for="`${idPrefix}-${option.key}`">{{ option.label }}</label>
                <small :id="`${idPrefix}-${option.key}-hint`">{{ option.hint }}</small>
              </span>
            </div>
          </fieldset>
          <p v-if="requiredWarning" class="conversion__warning">
            {{ t('panel.conversion.translation.requiredHint', { language: languageName }) }}
          </p>
        </template>
        <p
          v-if="fieldError('fromLocale') || fieldError('localized')"
          class="conversion__error"
          role="alert"
        >
          {{ fieldError('fromLocale') || fieldError('localized') }}
        </p>
        <p class="conversion__hint">{{ t('panel.conversion.translation.checkHint') }}</p>
        <footer class="conversion__actions">
          <AppButton variant="secondary" @click="open = false">{{
            t('panel.common.close')
          }}</AppButton>
          <AppButton type="submit" :busy="busy">{{ t('panel.conversion.check') }}</AppButton>
        </footer>
      </form>

      <template v-else-if="step === 'running' && current">
        <div class="conversion__progress">
          <p class="conversion__progress-label" role="status" aria-live="polite">
            {{
              t(
                current.state === 'converting'
                  ? 'panel.conversion.converting'
                  : 'panel.conversion.checking',
                { percent },
              )
            }}
          </p>
          <progress
            class="conversion__bar"
            :value="percent"
            max="100"
            :aria-label="t('panel.conversion.progress')"
          />
          <p class="conversion__hint">
            {{
              t(
                current.state === 'converting'
                  ? `panel.conversion.convertingHint${blockSuffix}`
                  : `panel.conversion.checkingHint${blockSuffix}`,
              )
            }}
          </p>
        </div>
        <footer class="conversion__actions">
          <AppButton
            v-if="current.state === 'checking'"
            variant="secondary"
            :busy="busy"
            @click="cancel"
          >
            {{ t('panel.conversion.cancel') }}
          </AppButton>
          <AppButton
            v-if="!running && (current.error !== null || message)"
            :disabled="running"
            @click="follow(current)"
          >
            {{ t('panel.conversion.retry') }}
          </AppButton>
        </footer>
      </template>

      <template v-else-if="step === 'failed' && current">
        <p class="conversion__summary">{{ t('panel.conversion.failed') }}</p>
        <footer class="conversion__actions">
          <AppButton variant="secondary" @click="open = false">{{
            t('panel.common.close')
          }}</AppButton>
        </footer>
      </template>

      <template v-else-if="step === 'report' && current">
        <AppNotice v-if="stale" tone="warning">
          {{ t(`panel.conversion.stale${blockSuffix}`) }}
          <template #actions>
            <AppButton variant="secondary" :busy="busy" @click="checkAgain">
              {{ t('panel.conversion.checkAgain') }}
            </AppButton>
          </template>
        </AppNotice>

        <p class="conversion__summary">
          {{ t('panel.conversion.checked', current.progress.processed) }}
          {{ t('panel.conversion.unchanged') }}
        </p>

        <ul v-if="rows.length > 0" class="conversion__outcomes">
          <li
            v-for="row in rows"
            :key="row.outcome"
            class="conversion__outcome"
            :class="`conversion__outcome--${row.outcome}`"
          >
            <strong>{{
              t(
                `${outcomeKeys.outcomes}.${row.outcome}`,
                { n: row.count, language: languageName },
                row.count,
              )
            }}</strong>
            <small v-if="outcomeHint(row)">{{ outcomeHint(row) }}</small>
            <ValueExamples
              v-if="row.examples.length > 0"
              class="conversion__examples"
              :examples="row.examples"
              :href="recordHref"
              :name="sampleLabel"
            />
            <span
              v-if="row.outcome !== 'kept' && rowLinks(row, row.examples).length > 0"
              class="conversion__samples"
            >
              <a
                v-for="id in rowLinks(row, row.examples)"
                :key="id"
                class="conversion__sample"
                :href="recordHref(id)"
                :aria-label="t('panel.conversion.openRecord', { name: sampleLabel(id) })"
                target="_blank"
                rel="noopener"
                >{{ sampleLabel(id) }}</a
              >
            </span>
          </li>
        </ul>
        <p v-else class="conversion__hint">{{ t('panel.conversion.noValues') }}</p>

        <div v-if="invalid.count > 0" class="conversion__outcome conversion__outcome--changed">
          <strong>{{ t('panel.conversion.invalid', invalid.count) }}</strong>
          <small>{{ t('panel.conversion.invalidHint') }}</small>
          <span class="conversion__samples">
            <a
              v-for="id in invalid.samples"
              :key="id"
              class="conversion__sample"
              :href="recordHref(id)"
              :aria-label="t('panel.conversion.openRecord', { name: sampleLabel(id) })"
              target="_blank"
              rel="noopener"
              >{{ sampleLabel(id) }}</a
            >
          </span>
        </div>

        <div v-if="conflicts.count > 0" class="conversion__conflicts" role="alert">
          <strong>{{ t('panel.conversion.conflicts', conflicts.count) }}</strong>
          <span class="conversion__samples">
            <a
              v-for="id in conflicts.samples"
              :key="id"
              class="conversion__sample"
              :href="recordHref(id)"
              :aria-label="t('panel.conversion.openRecord', { name: sampleLabel(id) })"
              target="_blank"
              rel="noopener"
              >{{ sampleLabel(id) }}</a
            >
          </span>
        </div>

        <p v-if="translation" class="conversion__hint">
          {{
            t(
              toTranslated
                ? 'panel.conversion.translation.siteOn'
                : 'panel.conversion.translation.siteOff',
              { language: languageName },
            )
          }}
        </p>
        <p v-if="requiredWarning" class="conversion__warning">
          {{ t('panel.conversion.translation.requiredHint', { language: languageName }) }}
        </p>

        <section v-if="adjustments.length > 0" class="conversion__adjustments">
          <h3 class="conversion__heading">{{ t('panel.conversion.adjustmentsTitle') }}</h3>
          <ul>
            <li v-for="(adjustment, index) in adjustments" :key="index">
              {{ adjustmentText(adjustment) }}
            </li>
          </ul>
        </section>

        <section class="conversion__runs" :aria-labelledby="`${idPrefix}-runs`">
          <h3 :id="`${idPrefix}-runs`" class="conversion__heading">
            {{ t('panel.conversion.runs.title') }}
          </h3>
          <ul class="conversion__facts">
            <li>{{ t(`panel.conversion.runs.here${blockSuffix}`, current.progress.processed) }}</li>
            <li>{{ t('panel.conversion.runs.migration') }}</li>
            <li v-if="losesValues">
              {{ t('panel.conversion.runs.backup') }}
              <a
                v-if="session.can('project.manage')"
                :href="router.resolve({ name: 'backups' }).href"
                :aria-label="t('panel.conversion.runs.backupLinkLabel')"
                target="_blank"
                rel="noopener"
                >{{ t('panel.conversion.runs.backupLink') }}</a
              >
            </li>
            <li v-if="losesValues">{{ t('panel.conversion.runs.undo') }}</li>
          </ul>
        </section>

        <footer class="conversion__actions">
          <AppButton variant="secondary" :busy="busy" @click="cancel">
            {{ t('panel.conversion.cancel') }}
          </AppButton>
          <AppButton :busy="busy" :disabled="conflicts.count > 0 || stale" @click="confirm">
            {{ confirmLabel }}
          </AppButton>
        </footer>
      </template>
    </div>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.conversion {
  display: grid;
  gap: var(--space-m);

  &__form {
    display: grid;
    gap: var(--space-m);
  }

  &__variant {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    margin: 0;
    padding: var(--space-s);
    background: var(--color-surface);
    border-radius: 9px;

    strong {
      display: block;
      font-weight: 500;
    }

    small {
      @include option-description;
    }
  }

  &__variant-icon {
    @include type-tile;
  }

  &__choices {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__choice {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);

    small {
      color: var(--color-faint);
    }

    // An option with a sentence under its label.
    &--described {
      align-items: flex-start;

      input {
        margin-top: 0.2em;
      }

      small {
        @include option-description;
      }
    }
  }

  &__progress {
    display: grid;
    gap: var(--space-xs);
  }

  &__progress-label,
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
      transition: width 0.2s ease;
    }

    &::-moz-progress-bar {
      background: var(--color-accent);
      border-radius: 999px;
    }
  }

  &__outcomes {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__outcome {
    display: grid;
    gap: 0.125rem;
    padding: var(--space-s);
    border: 1px solid var(--color-border);
    border-left-width: 3px;
    border-radius: var(--radius);

    small {
      font-size: var(--text-s);
      color: var(--color-muted);
    }

    &--kept {
      border-left-color: var(--color-success-fill);
    }

    &--changed {
      border-left-color: var(--color-warning-fill);
    }

    &--cleared {
      border-left-color: var(--color-danger);
    }
  }

  &__examples {
    margin-top: var(--space-xs);
  }

  &__samples {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-xs);
  }

  &__sample {
    font-size: var(--text-s);
  }

  &__conflicts {
    display: grid;
    gap: var(--space-xs);
    padding: var(--space-s);
    color: var(--color-danger);
    background: var(--color-danger-soft);
    border-radius: var(--radius);
  }

  &__adjustments {
    font-size: var(--text-s);

    ul {
      margin: var(--space-2xs) 0 0;
      padding-left: 1.25rem;
    }
  }

  // What confirming does, read last, just above the button.
  &__runs {
    display: grid;
    gap: var(--space-2xs);
    padding-top: var(--space-m);
    border-top: 1px solid var(--color-border);
  }

  &__facts {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding-left: 1.25rem;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__warning {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-warning);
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
