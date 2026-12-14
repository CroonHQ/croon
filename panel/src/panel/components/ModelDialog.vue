<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import AppTabs from '../../shared/components/AppTabs.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { toApiKey } from '../schema/apiKey'
import { progressPercent } from '../schema/conversion'
import { finishDeletion, refusedForRecords, type ModelDeletionJob } from '../schema/modelDeletion'
import { areaOf, builderRoute, isContentKind } from '../schema/modelKinds'
import {
  fallbacksOrNull,
  MODEL_DIALOG_TABS,
  modelTabsWithErrors,
  orderOptions,
  orderValue,
  parseOrder,
  previewImageFields,
  seoFallbackFields,
  type ModelDialogTab,
  type OrderOption,
} from '../schema/modelOptions'
import type { Model, ModelKind, NewRecordLocales, SeoFallbacks } from '../schema/types'
import type { ModelKindName, SchemaArea } from '../schema/modelKinds'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import ModelKindPicker from './ModelKindPicker.vue'

/**
 * Creates a model of `area` (a model, a block, or a form), or edits the
 * settings of `model`. A new model of the models area starts with its
 * kind, a collection or a singleton, chosen once and shown fixed
 * afterwards; then label, API name, description, and, for collections and
 * singletons, whose records are content, public reading, publishing on save
 * (no drafts, for content such as settings or a footer), and saving
 * incomplete drafts (disabled while saving publishes); when the project
 * has more than one language, also requiring every language and the
 * languages new records start with (hidden while every language is
 * required, since new records then start with all of them). A form has
 * none of these: its records are submissions, never published, and its
 * fields are never translated. Editing a collection or a singleton, whose
 * fields exist, adds two tabs: Presentation, with the preview image shown next to records and,
 * for collections, the order records are listed in; and SEO, with the
 * fields a record's page falls back to where its SEO field is empty.
 * Deleting asks to type the model's name first. A model with records is
 * refused; the panel then offers to delete it with its records, saying
 * how many go and asking to type its API name, and runs the job that
 * deletes them, with its progress, while the dialog stays open; the job
 * also writes the migration that deletes them on other installations.
 */
const props = defineProps<{
  model?: Model
  /** The area a new model is created in: a model when absent. */
  area?: SchemaArea
  /** The kind a new model of the models area starts as; a collection when absent. */
  kind?: ModelKindName
}>()

const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const router = useRouter()
const schema = useSchema()
const toasts = useToasts()
const { message, errors, capture, clear, fieldError } = useFormErrors(
  (key) =>
    [
      'kind',
      'label',
      'apiKey',
      'description',
      'newRecordLocales',
      'previewImageField',
      'defaultOrder',
      'defaultOrder.by',
    ].includes(key) || key.startsWith('seoFallbacks.'),
)

const form = reactive({
  label: '',
  apiKey: '',
  kind: 'collection' as ModelKind,
  description: '',
  publicRead: false,
  publishOnSave: false,
  incompleteDrafts: false,
  allLocalesRequired: false,
  personalData: false,
  newRecordLocales: 'all' as NewRecordLocales,
  /** A field ID, or `''` for none. */
  previewImageField: '',
  /** An order option's value (see `orderOptions`). */
  order: '',
  seoFallbacks: { title: null, description: null, image: null } as SeoFallbacks,
})
const activeTab = ref<ModelDialogTab>('settings')
const apiKeyEdited = ref(false)
const saving = ref(false)
const confirmingDelete = ref(false)
const deleting = ref(false)
/** Why deleting was refused, shown in the confirmation. */
const deleteError = ref('')
/** The records that go with the model, once deleting it alone was refused for them; null when they could not be counted. */
const recordCount = ref<number | null>(null)
const confirmingRecords = ref(false)
/** Deleting with the records: the job while it runs. */
const deletion = ref<ModelDeletionJob | null>(null)
const editing = computed(() => props.model !== undefined)

/** The kind a new model starts as, from the area it is created in. */
function newKind(): ModelKind {
  if (props.area === 'blocks') return 'block'
  if (props.area === 'forms') return 'form'

  return props.kind ?? 'collection'
}
/** The area of the model's kind, whose names the dialog uses. */
const kindArea = computed(() => areaOf(form.kind))
const translatable = computed(() => schema.localeCodes.value.length > 1 && isContentKind(form.kind))
const newRecordOptions = computed(() =>
  (['all', 'primary'] as const).map((value) => ({
    value,
    label: t(`panel.models.newRecordLocales.${value}`),
  })),
)
/** Presentation and SEO name fields, so they show once a model exists, and only for content. */
const tabbed = computed(() => props.model !== undefined && isContentKind(props.model.kind))
const failingTabs = computed(() => modelTabsWithErrors(Object.keys(errors.value)))
const tabs = computed(() =>
  MODEL_DIALOG_TABS.filter((tab) => tabbed.value || tab === 'settings').map((tab) => ({
    value: tab,
    label: t(`panel.models.tabs.${tab}`),
    invalid: failingTabs.value.includes(tab),
  })),
)
const previewFields = computed(() => (props.model ? previewImageFields(props.model) : []))
const orders = computed(() => (props.model ? orderOptions(props.model) : []))
const hasSeoField = computed(() => props.model?.fields.some((field) => field.type === 'seo'))
const fallbackParts = computed(() =>
  (['title', 'description', 'image'] as const).map((part) => ({
    part,
    fields: props.model ? seoFallbackFields(props.model, part) : [],
  })),
)

function orderLabel(option: OrderOption): string {
  if (option.field) {
    return t(`panel.models.defaultOrder.field.${option.direction ?? 'asc'}`, {
      name: option.field.label,
    })
  }

  if (option.by === 'manual') return t('panel.models.defaultOrder.manual')

  return option.direction === null
    ? t('panel.models.defaultOrder.none')
    : t(`panel.models.defaultOrder.${option.by}.${option.direction}`)
}

watch(
  open,
  (isOpen) => {
    if (!isOpen) return

    clear()
    confirmingDelete.value = false
    activeTab.value = 'settings'
    apiKeyEdited.value = editing.value
    Object.assign(form, {
      label: props.model?.label ?? '',
      apiKey: props.model?.apiKey ?? '',
      kind: props.model?.kind ?? newKind(),
      description: props.model?.description ?? '',
      publicRead: props.model?.publicRead ?? false,
      publishOnSave: props.model?.publishOnSave ?? false,
      incompleteDrafts: props.model?.incompleteDrafts ?? false,
      allLocalesRequired: props.model?.allLocalesRequired ?? false,
      personalData: props.model?.personalData ?? false,
      newRecordLocales: props.model?.newRecordLocales ?? 'all',
      previewImageField: props.model?.previewImageField ?? '',
      order: orderValue(props.model?.defaultOrder),
      seoFallbacks: { title: null, description: null, image: null, ...props.model?.seoFallbacks },
    })
  },
  // A page may mount it already open (`/models?new`), so it fills the form at once too.
  { immediate: true },
)

// New records of a model that needs every language start with all of them.
watch(
  () => form.allLocalesRequired,
  (required) => {
    if (required) form.newRecordLocales = 'all'
  },
)

watch(
  () => form.label,
  (label) => {
    if (!apiKeyEdited.value) form.apiKey = toApiKey(label)
  },
)

/** The settings of records of content (a collection's or a singleton's). */
function recordSettings(): Record<string, unknown> {
  const { publishOnSave, newRecordLocales, allLocalesRequired, personalData } = form

  return {
    publishOnSave,
    newRecordLocales,
    // Saving publishes too, so nothing is saved unfinished.
    incompleteDrafts: form.incompleteDrafts && !publishOnSave,
    allLocalesRequired,
    personalData,
  }
}

async function save(): Promise<void> {
  saving.value = true

  try {
    if (props.model) {
      const { label, apiKey, description, publicRead } = form
      await schema.change('models.update', {
        id: props.model.id,
        label,
        apiKey,
        description,
        ...(props.model.kind === 'form' ? {} : { publicRead }),
        ...(isContentKind(props.model.kind)
          ? {
              ...recordSettings(),
              previewImageField: form.previewImageField || null,
              seoFallbacks: fallbacksOrNull(form.seoFallbacks),
              ...(props.model.kind === 'collection'
                ? { defaultOrder: parseOrder(form.order) }
                : {}),
            }
          : {}),
      })
      open.value = false
      toasts.show(t('panel.toasts.modelSaved'))
    } else {
      const { label, apiKey, kind, description } = form
      const result = await schema.change<{ model: Model }>('models.create', {
        label,
        apiKey,
        kind,
        description,
        ...(form.kind === 'form' ? {} : { publicRead: form.kind !== 'block' && form.publicRead }),
        ...(isContentKind(form.kind) ? recordSettings() : {}),
      })
      open.value = false
      toasts.show(t('panel.toasts.modelCreated'))
      await router.push(builderRoute(result.model))
    }
  } catch (error) {
    capture(error)
    showFirstError()
  } finally {
    saving.value = false
  }
}

/** Keeps the tab shown when it holds an error; otherwise shows the first one that does. */
function showFirstError(): void {
  const [first] = failingTabs.value

  if (first && !failingTabs.value.includes(activeTab.value)) activeTab.value = first
}

watch([confirmingDelete, confirmingRecords], ([isOpen, withRecords]) => {
  if (isOpen || withRecords) deleteError.value = ''
})

async function remove(): Promise<void> {
  if (!props.model) return

  deleting.value = true

  try {
    await schema.change('models.delete', { id: props.model.id })
    confirmingDelete.value = false
    open.value = false
    toasts.show(t('panel.toasts.modelDeleted'))
    await router.push({ name: areaOf(props.model.kind) })
  } catch (error) {
    if (refusedForRecords(error)) {
      await offerWithRecords(props.model)

      return
    }

    capture(error)
    deleteError.value = fieldError('id') ?? message.value
    clear()
  } finally {
    deleting.value = false
  }
}

/** Offers to delete the model with its records, saying how many there are. */
async function offerWithRecords(model: Model): Promise<void> {
  try {
    recordCount.value = (
      await operation<{ total: number }>('records.list', { modelId: model.id, limit: 1 })
    ).total
  } catch {
    recordCount.value = null
  }

  confirmingDelete.value = false
  confirmingRecords.value = true
}

/** Deletes the model with its records: starts the job and runs it to the end. */
async function removeWithRecords(): Promise<void> {
  if (!props.model) return

  const model = props.model

  deleting.value = true
  deleteError.value = ''

  try {
    const { job } = await operation<{ job: ModelDeletionJob }>('models.delete', {
      id: model.id,
      deleteRecords: true,
      confirm: model.apiKey,
    })
    deletion.value = job
    const last = await finishDeletion(job, (seen) => (deletion.value = seen))

    if (last.state !== 'done') {
      deleteError.value = t('panel.models.deleteWithRecordsFailed')

      return
    }

    await schema.load()
    confirmingRecords.value = false
    open.value = false
    toasts.show(t('panel.toasts.modelDeleted'))
    await router.push({ name: areaOf(model.kind) })
  } catch (error) {
    capture(error)
    deleteError.value = fieldError('id') ?? message.value
    clear()
  } finally {
    deleting.value = false
    deletion.value = null
  }
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="editing ? t(`panel.${kindArea}.settings`) : t(`panel.${kindArea}.create`)"
  >
    <form class="model-dialog" novalidate @submit.prevent="save">
      <p v-if="message" class="model-dialog__error" role="alert">{{ message }}</p>
      <AppTabs
        v-model="activeTab"
        :tabs="tabs"
        :label="t('panel.models.tabs.label')"
        hide-single-tab
      >
        <template #settings>
          <div class="model-dialog__panel">
            <FormField
              v-if="kindArea === 'models'"
              id="model-kind"
              v-slot="{ describedBy }"
              group
              :label="t('panel.models.kind')"
              :hint="editing ? t('panel.models.kindFixed') : undefined"
              :error="fieldError('kind')"
            >
              <ModelKindPicker
                v-model="form.kind"
                name="model-kind"
                labelledby="model-kind-label"
                :described-by="describedBy"
                :readonly="editing"
              />
            </FormField>
            <FormField
              id="model-label"
              v-slot="{ describedBy }"
              :label="t('panel.models.label')"
              :error="fieldError('label')"
            >
              <input
                id="model-label"
                v-model="form.label"
                :aria-describedby="describedBy"
                required
                autocomplete="off"
              />
            </FormField>
            <FormField
              id="model-api-key"
              v-slot="{ describedBy }"
              :label="t('panel.models.apiKey')"
              :hint="t('panel.models.apiKeyHint')"
              :error="fieldError('apiKey')"
            >
              <input
                id="model-api-key"
                v-model="form.apiKey"
                :aria-describedby="describedBy"
                spellcheck="false"
                autocomplete="off"
                @input="apiKeyEdited = true"
              />
            </FormField>
            <FormField
              id="model-description"
              :label="t('panel.models.description')"
              :error="fieldError('description')"
            >
              <textarea id="model-description" v-model="form.description" rows="2" />
            </FormField>
            <template v-if="isContentKind(form.kind)">
              <label class="model-dialog__check">
                <AppSwitch v-model="form.publicRead" />
                <span>
                  {{ t('panel.models.publicRead') }}
                  <small>{{ t('panel.models.publicReadHint') }}</small>
                </span>
              </label>
              <label class="model-dialog__check">
                <AppSwitch v-model="form.publishOnSave" />
                <span>
                  {{ t('panel.models.publishOnSave') }}
                  <small>{{ t('panel.models.publishOnSaveHint') }}</small>
                </span>
              </label>
              <label class="model-dialog__check">
                <AppSwitch
                  :model-value="form.incompleteDrafts && !form.publishOnSave"
                  :disabled="form.publishOnSave"
                  @update:model-value="form.incompleteDrafts = $event"
                />
                <span>
                  {{ t('panel.models.incompleteDrafts') }}
                  <small>{{
                    form.publishOnSave
                      ? t('panel.models.incompleteDraftsPublishOnSave')
                      : t('panel.models.incompleteDraftsHint')
                  }}</small>
                </span>
              </label>
              <label v-if="translatable" class="model-dialog__check">
                <AppSwitch v-model="form.allLocalesRequired" />
                <span>
                  {{ t('panel.models.allLocalesRequired') }}
                  <small>{{ t('panel.models.allLocalesRequiredHint') }}</small>
                </span>
              </label>
              <label class="model-dialog__check">
                <AppSwitch v-model="form.personalData" />
                <span>
                  {{ t('panel.models.personalData') }}
                  <small>{{ t('panel.models.personalDataHint') }}</small>
                </span>
              </label>
            </template>
            <FormField
              v-if="translatable && !form.allLocalesRequired"
              id="model-new-record-locales"
              :label="t('panel.models.newRecordLocales.label')"
              :hint="t('panel.models.newRecordLocales.hint')"
              :error="fieldError('newRecordLocales')"
            >
              <SegmentedControl
                id="model-new-record-locales"
                v-model="form.newRecordLocales"
                name="model-new-record-locales"
                labelledby="model-new-record-locales-label"
                described-by="model-new-record-locales-hint"
                :options="newRecordOptions"
              />
            </FormField>
          </div>
        </template>
        <template #presentation>
          <div class="model-dialog__panel">
            <FormField
              id="model-preview-image"
              v-slot="{ describedBy }"
              :label="t('panel.models.previewImage.label')"
              :hint="
                previewFields.length > 0
                  ? t('panel.models.previewImage.hint')
                  : t('panel.models.previewImage.noFields')
              "
              :error="fieldError('previewImageField')"
            >
              <select
                id="model-preview-image"
                v-model="form.previewImageField"
                :aria-describedby="describedBy"
                :disabled="previewFields.length === 0 && !form.previewImageField"
              >
                <option value="">{{ t('panel.models.previewImage.none') }}</option>
                <option v-for="field in previewFields" :key="field.id" :value="field.id">
                  {{ field.label }}
                </option>
              </select>
            </FormField>
            <FormField
              v-if="form.kind === 'collection'"
              id="model-default-order"
              v-slot="{ describedBy }"
              :label="t('panel.models.defaultOrder.label')"
              :hint="t('panel.models.defaultOrder.hint')"
              :error="fieldError('defaultOrder') ?? fieldError('defaultOrder.by')"
            >
              <select id="model-default-order" v-model="form.order" :aria-describedby="describedBy">
                <option v-for="option in orders" :key="option.value" :value="option.value">
                  {{ orderLabel(option) }}
                </option>
              </select>
            </FormField>
          </div>
        </template>
        <template #seo>
          <div class="model-dialog__panel">
            <p class="model-dialog__intro">
              {{ hasSeoField ? t('panel.models.seo.intro') : t('panel.models.seo.noSeoField') }}
            </p>
            <FormField
              v-for="{ part, fields } in fallbackParts"
              :id="`model-seo-${part}`"
              :key="part"
              v-slot="{ describedBy }"
              :label="t(`panel.models.seo.${part}`)"
              :hint="part === 'image' ? t('panel.models.seo.imageHint') : undefined"
              :error="fieldError(`seoFallbacks.${part}`)"
            >
              <select
                :id="`model-seo-${part}`"
                v-model="form.seoFallbacks[part]"
                :aria-describedby="describedBy"
              >
                <option :value="null">{{ t('panel.models.seo.none') }}</option>
                <option v-for="field in fields" :key="field.id" :value="field.id">
                  {{ field.label }}
                </option>
              </select>
            </FormField>
          </div>
        </template>
      </AppTabs>

      <footer class="model-dialog__actions">
        <AppButton v-if="editing" variant="danger" @click="confirmingDelete = true">
          {{ t('panel.common.delete') }}
        </AppButton>
        <AppButton type="submit" :busy="saving">
          {{ editing ? t('panel.common.save') : t(`panel.${kindArea}.create`) }}
        </AppButton>
      </footer>
    </form>
    <ConfirmDialog
      v-if="model"
      v-model:open="confirmingDelete"
      :title="t('panel.confirm.deleteTitle', { name: model.label })"
      :action="t(`panel.${kindArea}.delete`)"
      :type-to-confirm="model.label"
      :busy="deleting"
      :error="deleteError"
      @confirm="remove"
    >
      <p>{{ t(`panel.${kindArea}.deleteText`) }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-if="model"
      v-model:open="confirmingRecords"
      :title="t('panel.models.deleteWithRecordsTitle', { name: model.label })"
      :action="t('panel.models.deleteWithRecords')"
      :type-to-confirm="model.apiKey"
      :busy="deleting"
      :error="deleteError"
      @confirm="removeWithRecords"
    >
      <p>
        {{
          recordCount === null
            ? t('panel.models.deleteWithRecordsUnknown')
            : t('panel.models.deleteWithRecordsText', { n: recordCount }, recordCount)
        }}
      </p>
      <p>{{ t('panel.models.deleteWithRecordsMigration') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
      <template v-if="deletion">
        <p role="status" aria-live="polite">
          {{ t('panel.models.deletingRecords', { percent: progressPercent(deletion) }) }}
        </p>
        <progress
          class="model-dialog__progress"
          :value="progressPercent(deletion)"
          max="100"
          :aria-label="t('panel.models.deleteWithRecords')"
        />
      </template>
    </ConfirmDialog>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.model-dialog {
  display: grid;
  gap: var(--space-m);

  &__progress {
    width: 100%;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__panel {
    display: grid;
    gap: var(--space-m);
  }

  &__intro {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: flex-start;
    font-size: var(--text-s);

    input {
      margin-top: 0.125rem;
    }

    small {
      @include option-description;
    }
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
