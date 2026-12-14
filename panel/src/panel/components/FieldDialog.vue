<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import AppTabs from '../../shared/components/AppTabs.vue'
import FormField from '../../shared/components/FormField.vue'
import { useSession } from '../auth/session'
import { conditionEditor, generationEditor, type ConditionTarget } from '../registries'
import { toApiKey } from '../schema/apiKey'
import {
  canGenerate,
  FIELD_DIALOG_TABS,
  hasValidationsTab,
  isFieldDialogErrorShown,
  tabsWithErrors,
  type FieldDialogTab,
} from '../schema/fieldDialog'
import { fieldType, needsValue } from '../schema/fieldTypes'
import {
  familyColor,
  variantOf,
  variantsFor,
  variantText,
  type FieldVariant,
} from '../schema/fieldVariants'
import { isContentKind } from '../schema/modelKinds'
import type {
  Condition,
  Field,
  FieldTypeName,
  Generation,
  Model,
  Presentation,
  Validations,
} from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import FieldInput from './FieldInput.vue'
import FieldPresentation from './FieldPresentation.vue'
import FieldSettings from './FieldSettings.vue'
import FieldTypePicker from './FieldTypePicker.vue'
import FieldValidations from './FieldValidations.vue'

/**
 * Adds a field to `model` (first choosing its variant, a type with preset
 * settings, in a wider dialog with a search over the variants), inside the
 * tab or group `section` when given, or edits `field`.
 * Its options sit in tabs: Settings, Validations, Default value, and
 * Presentation; a tab holding an error is marked, and saving with errors
 * shows the first such tab. When a package registers a condition editor,
 * Presentation shows it too, and saving sends the field's condition; a
 * generation editor likewise, in a tab of its own. The variant is
 * shown, fixed, once the field exists; "Change type" asks the
 * builder to convert it (`convert`). Once the model has records, switching
 * "Translated" asks the builder to convert its values too (`translate`)
 * instead of changing the setting here. "Use as record title" saves the
 * field, then the model's title field. Delete asks the builder to delete
 * the field (`delete`): it confirms on top of this dialog, which stays open
 * until the field is gone, and shows `deleteBusy` on the button while it
 * gets ready to ask.
 */
const props = defineProps<{
  model: Model
  field?: Field
  section?: string | null
  deleteBusy?: boolean
}>()

const emit = defineEmits<{
  convert: [field: Field]
  translate: [field: Field]
  delete: [field: Field]
}>()
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const session = useSession()
const schema = useSchema()
const toasts = useToasts()
const { errors, message, capture, clear, fieldError } = useFormErrors(isFieldDialogErrorShown)

const type = ref<FieldTypeName | null>(null)
const form = reactive({
  label: '',
  apiKey: '',
  required: false,
  localized: false,
  default: null as unknown,
  settings: {} as Record<string, unknown>,
  validations: {} as Validations,
  presentation: defaultPresentation('text', {}),
})
/** When the field shows; saved only while a condition editor edits it. */
const condition = ref<Condition | null>(null)
const editor = conditionEditor()
/** How the value is generated; saved only while a generation editor edits it. */
const generation = ref<Generation | null>(null)
const generatorEditor = generationEditor()
const useAsTitle = ref(false)
const activeTab = ref<FieldDialogTab>('settings')
const apiKeyEdited = ref(false)
const saving = ref(false)
/** Whether the model has records, so translation changes by converting values. */
const hasRecords = ref(false)
/** False while finding out whether it has, when that decides what Translated does. */
const recordsKnown = ref(true)
/** The form as it opened, to tell whether it has unsaved edits. */
const initial = ref('')
const editing = computed(() => props.field !== undefined)
const convertible = computed(
  () => editing.value && schema.editable.value && session.can('schema.manage'),
)
/**
 * Whether translation applies: with several languages, and in models of
 * content; a block's values follow the translation of the field that holds
 * them, and a form's are never translated (the site translates its labels).
 */
const multilingual = computed(
  () => schema.localeCodes.value.length > 1 && isContentKind(props.model.kind),
)
const hasDefault = computed(() => type.value !== null && fieldType(type.value).acceptsDefault)
// Until a type is chosen, the tab is a text's.
const hasValidations = computed(() =>
  hasValidationsTab(type.value ?? 'text', {
    inBlock: props.model.kind === 'block',
    inForm: props.model.kind === 'form',
  }),
)
const variant = computed(() => (type.value === null ? null : variantOf(type.value, form.settings)))
/** The other fields of the model, which settings such as a slug's source may name. */
const otherFields = computed(() =>
  props.model.fields.filter((field) => field.id !== props.field?.id),
)
const draftField = computed<Field | null>(() =>
  type.value === null ? null : { id: 'f_new', type: type.value, ...form },
)
const unique = computed(() => form.validations.unique === true)
const conditionTarget = computed<ConditionTarget>(() => ({
  kind: 'field',
  id: props.field?.id,
  localized: form.localized,
}))
/** Whether the dialog shows and sends how the field is generated. */
const generates = computed(
  () =>
    generatorEditor !== undefined &&
    type.value !== null &&
    canGenerate(type.value, props.model.kind) &&
    (generation.value !== null ||
      props.field?.generation != null ||
      generatorEditor.offers(props.model, props.field?.id)),
)
const failingTabs = computed(() => tabsWithErrors(Object.keys(errors.value)))
const tabs = computed(() =>
  FIELD_DIALOG_TABS.filter(
    (tab) =>
      (tab !== 'default' || hasDefault.value) &&
      (tab !== 'validations' || hasValidations.value) &&
      (tab !== 'generation' || generates.value),
  ).map((tab) => ({
    value: tab,
    label:
      tab === 'generation' && generatorEditor
        ? t(generatorEditor.label)
        : t(`panel.fields.tabs.${tab}`),
    invalid: failingTabs.value.includes(tab),
  })),
)

function defaultPresentation(name: FieldTypeName, settings: Record<string, unknown>): Presentation {
  return { help: '', placeholder: '', editor: fieldType(name).editors(settings)[0], width: 100 }
}

watch(open, (isOpen) => {
  if (!isOpen) return

  void findRecords()
  clear()
  activeTab.value = 'settings'
  apiKeyEdited.value = editing.value
  type.value = props.field?.type ?? null
  useAsTitle.value = props.field !== undefined && props.model.titleField === props.field.id
  Object.assign(form, {
    label: props.field?.label ?? '',
    apiKey: props.field?.apiKey ?? '',
    required: props.field ? needsValue(props.field) : false,
    localized: props.field?.localized ?? false,
    default: props.field?.default ?? null,
    settings: { ...(props.field?.settings ?? {}) },
    validations: { ...(props.field?.validations ?? {}) },
    presentation: { ...(props.field?.presentation ?? defaultPresentation('text', {})) },
  })
  condition.value = props.field?.condition ?? null
  generation.value = props.field?.generation ?? null
  initial.value = snapshot()
})

function snapshot(): string {
  return JSON.stringify({
    form,
    useAsTitle: useAsTitle.value,
    condition: condition.value,
    generation: generation.value,
  })
}

watch(
  () => form.label,
  (label) => {
    if (!apiKeyEdited.value) form.apiKey = toApiKey(label)
  },
)

function chooseVariant(chosen: FieldVariant): void {
  type.value = chosen.type
  // The tab shown before Back may not exist for this type.
  activeTab.value = 'settings'
  form.settings = { ...chosen.settings }
  form.validations = {}
  form.default = null
  generation.value = null
  form.required &&= fieldType(chosen.type).canBeRequired !== false
  form.presentation = defaultPresentation(chosen.type, chosen.settings)
  // The picker that had focus is gone: the form starts at its name.
  void nextTick(() => document.getElementById('field-label')?.focus())
}

/** Finds whether the model has records, which only matters for an existing translatable field. */
async function findRecords(): Promise<void> {
  hasRecords.value = false

  if (!props.field || !multilingual.value) return

  recordsKnown.value = false

  try {
    const { total } = await operation<{ total: number }>('records.list', {
      modelId: props.model.id,
      limit: 1,
    })
    hasRecords.value = total > 0
  } catch {
    // Saving then answers that translation cannot change, as it always did.
  } finally {
    recordsKnown.value = true
  }
}

/**
 * Switches translation on or off: a plain setting while the model has no
 * records; with records, a conversion of the stored values. Other edits
 * made in the dialog are saved first, so none is lost; if they cannot be
 * saved, their errors show and nothing is converted.
 */
async function setLocalized(localized: boolean): Promise<void> {
  const field = props.field

  if (!field || !hasRecords.value || !convertible.value) {
    form.localized = localized

    return
  }

  if (snapshot() !== initial.value && !(await persist())) return

  open.value = false
  emit('translate', field)
}

/** The model's title field once this field is saved as `id`. */
function titleFieldAfter(id: string): string | null {
  if (useAsTitle.value && fieldType(type.value ?? 'text').canBeTitle) return id

  return props.model.titleField === id ? null : (props.model.titleField ?? null)
}

async function saveField(): Promise<Field> {
  // A unique field has no default: every new record would start with it.
  const body = {
    ...form,
    default: unique.value ? null : form.default,
    ...(editor ? { condition: condition.value } : {}),
    ...(generates.value ? { generation: generation.value } : {}),
  }
  const result = props.field
    ? await operation<{ field: Field }>('fields.update', {
        modelId: props.model.id,
        id: props.field.id,
        ...body,
      })
    : await operation<{ field: Field }>('fields.create', {
        modelId: props.model.id,
        type: type.value,
        ...(props.section ? { section: props.section } : {}),
        ...body,
      })

  return result.field
}

/**
 * Saves the field, then the model's title field if it changes, and reloads
 * the schema; resolves to whether the field was saved. Problems after the
 * field is saved show as toasts.
 */
async function persist(): Promise<boolean> {
  saving.value = true
  clear()

  let saved: Field

  try {
    saved = await saveField()
  } catch (error) {
    capture(error)
    showFirstError()
    saving.value = false

    return false
  }

  const titleField = titleFieldAfter(saved.id)

  if (titleField !== (props.model.titleField ?? null)) {
    try {
      await operation('models.update', { id: props.model.id, titleField })
    } catch {
      toasts.show(t('panel.toasts.titleFailed'), 'error')
    }
  }

  try {
    await schema.load()
    toasts.show(t(editing.value ? 'panel.toasts.fieldSaved' : 'panel.toasts.fieldCreated'))
  } catch {
    toasts.show(t('panel.toasts.fieldNotRefreshed'), 'error')
  }

  saving.value = false

  return true
}

/**
 * Saves the field. Once it is saved the dialog closes, whatever happens
 * next, so a new field is never submitted twice.
 */
async function save(): Promise<void> {
  if (await persist()) open.value = false
}

/** Keeps the tab shown when it holds an error; otherwise shows the first one that does. */
function showFirstError(): void {
  const [first] = failingTabs.value

  if (first && !failingTabs.value.includes(activeTab.value)) activeTab.value = first
}

/** Closes the dialog and hands the field to the conversion dialog. */
function convert(): void {
  if (!props.field) return

  open.value = false
  emit('convert', props.field)
}

function remove(): void {
  if (props.field) emit('delete', props.field)
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="editing ? t('panel.fields.edit', { name: field?.label }) : t('panel.fields.add')"
    :description="
      variant === null ? t('panel.fields.chooseType') : t(variantText(variant, 'label'))
    "
    :width="type === null ? 'l' : 'm'"
  >
    <FieldTypePicker
      v-if="type === null"
      :variants="variantsFor(model.kind, schema.schema.value ?? undefined)"
      searchable
      @choose="chooseVariant"
    />

    <form v-else class="field-dialog" novalidate @submit.prevent="save">
      <p v-if="message" class="field-dialog__error" role="alert">{{ message }}</p>

      <AppTabs v-model="activeTab" :tabs="tabs" :label="t('panel.fields.tabs.label')">
        <template #settings>
          <div class="field-dialog__row">
            <FormField
              id="field-label"
              v-slot="{ describedBy }"
              :label="t('panel.fields.label')"
              :error="fieldError('label')"
            >
              <input
                id="field-label"
                v-model="form.label"
                :aria-describedby="describedBy"
                autocomplete="off"
                required
              />
            </FormField>
            <FormField
              id="field-api-key"
              v-slot="{ describedBy }"
              :label="t('panel.fields.apiKey')"
              :error="fieldError('apiKey')"
            >
              <input
                id="field-api-key"
                v-model="form.apiKey"
                :aria-describedby="describedBy"
                spellcheck="false"
                autocomplete="off"
                @input="apiKeyEdited = true"
              />
            </FormField>
          </div>
          <p v-if="variant" class="field-dialog__variant">
            <span
              class="field-dialog__variant-icon"
              :class="`field-dialog__variant-icon--${familyColor(variant)}`"
            >
              <AppIcon :icon="variant.icon" :size="15" />
            </span>
            <span class="field-dialog__variant-text">
              <strong>{{ t(variantText(variant, 'label')) }}</strong>
              <small>{{
                editing ? t('panel.fields.variantFixed') : t(variantText(variant, 'hint'))
              }}</small>
            </span>
            <AppButton v-if="convertible" variant="secondary" @click="convert">
              {{ t('panel.conversion.changeType') }}
            </AppButton>
          </p>
          <FieldSettings
            v-model="form.settings"
            :type="type"
            :fields="otherFields"
            :field-error="fieldError"
          />
          <label v-if="multilingual" class="field-dialog__check">
            <AppSwitch
              :model-value="form.localized"
              :disabled="!recordsKnown || saving"
              @update:model-value="setLocalized"
            />
            {{ t('panel.fields.localized') }}
          </label>
          <p v-if="multilingual && hasRecords && convertible" class="field-dialog__hint">
            {{ t('panel.fields.localizedConverts') }}
          </p>
          <p v-if="fieldError('localized')" class="field-dialog__error" role="alert">
            {{ t('panel.fields.localizedLocked') }}
          </p>
        </template>

        <template #validations>
          <FieldValidations
            v-model:required="form.required"
            v-model:validations="form.validations"
            v-model:settings="form.settings"
            :type="type"
            :field-error="fieldError"
            :in-block="model.kind === 'block'"
            :in-form="model.kind === 'form'"
          />
        </template>

        <template #default>
          <p v-if="unique" class="field-dialog__hint">{{ t('panel.fields.uniqueNoDefault') }}</p>
          <FormField
            v-else-if="draftField"
            id="field-default"
            v-slot="{ describedBy }"
            :label="t('panel.fields.default')"
            :hint="model.kind === 'form' ? t('panel.fields.defaultHintForm') : undefined"
            :error="fieldError('default')"
          >
            <FieldInput
              id="field-default"
              v-model="form.default"
              :field="draftField"
              :described-by="describedBy"
            />
          </FormField>
        </template>

        <template #presentation>
          <FieldPresentation
            v-model="form.presentation"
            v-model:title="useAsTitle"
            :type="type"
            :settings="form.settings"
            :field-error="fieldError"
            :in-form="model.kind === 'form'"
          />
          <component
            :is="editor.component"
            v-if="editor"
            v-model="condition"
            :model="model"
            :target="conditionTarget"
            :field-error="fieldError"
          />
        </template>

        <template #generation>
          <component
            :is="generatorEditor.component"
            v-if="generatorEditor && type"
            v-model="generation"
            :model="model"
            :field-id="field?.id"
            :type="type"
            :field-error="fieldError"
          />
        </template>
      </AppTabs>

      <footer class="field-dialog__actions">
        <AppButton v-if="editing" variant="danger" :busy="deleteBusy" @click="remove">
          {{ t('panel.common.delete') }}
        </AppButton>
        <AppButton v-else variant="secondary" @click="type = null">{{
          t('panel.common.back')
        }}</AppButton>
        <AppButton type="submit" :busy="saving">
          {{ editing ? t('panel.common.save') : t('panel.fields.add') }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.field-dialog {
  display: grid;
  gap: var(--space-m);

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

  &__variant-text {
    flex: 1;
    min-width: 0;
  }

  &__row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-m);
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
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
