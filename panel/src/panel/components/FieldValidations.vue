<script setup lang="ts">
import { X } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import { fieldExtensions, parseExtensions } from '../media/assets'
import { fieldType } from '../schema/fieldTypes'
import { withOptional } from '../schema/fieldSettingsValues'
import { offeredValidations } from '../schema/fieldDialog'
import { PATTERN_PRESETS } from '../schema/patternPresets'
import type {
  Bounds,
  FieldTypeName,
  PatternValidation,
  ValidationName,
  Validations,
} from '../schema/types'

/**
 * The Validations tab of the field dialog: whether a value is required to
 * publish (or, in a form, to send it), for types that can be required, and
 * the validations on offer (see `offeredValidations`), among them a form's
 * yes or no that must be ticked, with the message sites show when it is
 * not. Emptying the inputs of a validation turns it off; turned-off
 * validations are left out of the object, as the server stores them.
 * Fields of blocks are never unique, as their values live inside other
 * records, nor are a form's, as a refused submission would tell a visitor
 * what others sent. A media field's extensions are a setting of its type,
 * shown here as what it accepts. A form's message for a value that does not
 * match is for visitors: sites show it.
 */
const props = withDefaults(
  defineProps<{
    type: FieldTypeName
    fieldError: (key: string) => string | undefined
    /** Whether the field belongs to a block model. */
    inBlock?: boolean
    /** Whether the field belongs to a form. */
    inForm?: boolean
  }>(),
  { inBlock: false, inForm: false },
)

const required = defineModel<boolean>('required', { required: true })
const validations = defineModel<Validations>('validations', { required: true })
const settings = defineModel<Record<string, unknown>>('settings', { required: true })
const { t } = useI18n()

const newValue = ref('')
const offered = computed(() =>
  offeredValidations(props.type, { inBlock: props.inBlock, inForm: props.inForm }),
)
const pattern = computed<PatternValidation>(() => ({
  regex: '',
  description: '',
  ...validations.value.pattern,
}))

function supports(name: ValidationName): boolean {
  return offered.value.includes(name)
}

/** A validation set to `undefined` is turned off and not sent. */
function set<K extends ValidationName>(name: K, value: Validations[K] | undefined): void {
  validations.value = { ...validations.value, [name]: value }
}

function setBound(name: 'length' | 'range', bound: keyof Bounds, event: Event): void {
  const raw = (event.target as HTMLInputElement).value
  const next: Bounds = { ...validations.value[name], [bound]: raw === '' ? undefined : Number(raw) }

  set(name, next.min === undefined && next.max === undefined ? undefined : next)
}

function setPattern(changes: Partial<PatternValidation>): void {
  const next = { ...pattern.value, ...changes }

  set('pattern', next.regex === '' && next.description === '' ? undefined : next)
}

/** The extensions a media field takes, as typed; empty for any. */
function setExtensions(event: Event): void {
  const extensions = parseExtensions((event.target as HTMLInputElement).value)

  settings.value = withOptional(
    settings.value,
    'extensions',
    extensions.length > 0 ? extensions : null,
  )
}

function applyPreset(event: Event): void {
  const select = event.target as HTMLSelectElement
  const preset = PATTERN_PRESETS.find((item) => item.key === select.value)

  if (preset) {
    setPattern({
      regex: preset.regex,
      description: t(`panel.validations.presetNames.${preset.key}`),
    })
  }

  select.value = ''
}

function addValue(): void {
  const value = newValue.value.trim()
  const values = validations.value.values ?? []

  if (value !== '' && !values.includes(value)) set('values', [...values, value])

  newValue.value = ''
}

function removeValue(value: string): void {
  const values = (validations.value.values ?? []).filter((item) => item !== value)

  set('values', values.length > 0 ? values : undefined)
}
</script>

<template>
  <div class="field-validations">
    <label v-if="fieldType(type).canBeRequired !== false" class="field-validations__switch">
      <AppSwitch v-model="required" />
      {{ t(inForm ? 'panel.fields.requiredForm' : 'panel.fields.required') }}
    </label>

    <div v-if="supports('unique')" class="field-validations__switch-field">
      <label class="field-validations__switch">
        <AppSwitch
          :model-value="validations.unique === true"
          aria-describedby="validation-unique-hint"
          @update:model-value="set('unique', $event ? true : undefined)"
        />
        {{ t('panel.validations.unique') }}
      </label>
      <p
        v-if="fieldError('validations.unique')"
        id="validation-unique-hint"
        class="field-validations__error"
        role="alert"
      >
        {{ fieldError('validations.unique') }}
      </p>
      <p v-else id="validation-unique-hint" class="field-validations__hint">
        {{ t('panel.validations.uniqueHint') }}
      </p>
    </div>

    <div v-if="supports('accepted')" class="field-validations__switch-field">
      <label class="field-validations__switch">
        <AppSwitch
          :model-value="validations.accepted !== undefined"
          aria-describedby="validation-accepted-hint"
          @update:model-value="set('accepted', $event ? { description: '' } : undefined)"
        />
        {{ t('panel.validations.accepted') }}
      </label>
      <p
        v-if="fieldError('validations.accepted')"
        id="validation-accepted-hint"
        class="field-validations__error"
        role="alert"
      >
        {{ fieldError('validations.accepted') }}
      </p>
      <p v-else id="validation-accepted-hint" class="field-validations__hint">
        {{ t('panel.validations.acceptedHint') }}
      </p>
    </div>

    <FormField
      v-if="supports('accepted') && validations.accepted"
      id="validation-accepted-description"
      v-slot="{ describedBy }"
      :label="t('panel.validations.patternDescriptionForm')"
      :hint="t('panel.validations.acceptedDescriptionHint')"
      :error="fieldError('validations.accepted.description')"
    >
      <input
        id="validation-accepted-description"
        :value="validations.accepted.description"
        :aria-describedby="describedBy"
        autocomplete="off"
        @input="set('accepted', { description: ($event.target as HTMLInputElement).value })"
      />
    </FormField>

    <template v-for="name in ['length', 'range'] as const" :key="name">
      <div v-if="supports(name)" class="field-validations__row">
        <FormField
          :id="`validation-${name}-min`"
          v-slot="{ describedBy }"
          :label="t(name === 'length' ? 'panel.validations.minLength' : 'panel.validations.min')"
          :error="fieldError(`validations.${name}.min`) ?? fieldError(`validations.${name}`)"
        >
          <input
            :id="`validation-${name}-min`"
            type="number"
            :min="name === 'length' ? 0 : undefined"
            :step="name === 'length' ? 1 : 'any'"
            :value="validations[name]?.min ?? ''"
            :aria-describedby="describedBy"
            @input="setBound(name, 'min', $event)"
          />
        </FormField>
        <FormField
          :id="`validation-${name}-max`"
          v-slot="{ describedBy }"
          :label="t(name === 'length' ? 'panel.validations.maxLength' : 'panel.validations.max')"
          :error="fieldError(`validations.${name}.max`)"
        >
          <input
            :id="`validation-${name}-max`"
            type="number"
            :min="name === 'length' ? 0 : undefined"
            :step="name === 'length' ? 1 : 'any'"
            :value="validations[name]?.max ?? ''"
            :aria-describedby="describedBy"
            @input="setBound(name, 'max', $event)"
          />
        </FormField>
      </div>
    </template>

    <template v-if="supports('pattern')">
      <FormField id="validation-pattern-preset" :label="t('panel.validations.presets')">
        <select id="validation-pattern-preset" @change="applyPreset">
          <option value="" />
          <option v-for="preset in PATTERN_PRESETS" :key="preset.key" :value="preset.key">
            {{ t(`panel.validations.presetNames.${preset.key}`) }}
          </option>
        </select>
      </FormField>
      <FormField
        id="validation-pattern-regex"
        v-slot="{ describedBy }"
        :label="t('panel.validations.regex')"
        :hint="t('panel.validations.regexHint')"
        :error="fieldError('validations.pattern.regex') ?? fieldError('validations.pattern')"
      >
        <input
          id="validation-pattern-regex"
          :value="pattern.regex"
          :aria-describedby="describedBy"
          spellcheck="false"
          autocomplete="off"
          @input="setPattern({ regex: ($event.target as HTMLInputElement).value })"
        />
      </FormField>
      <FormField
        id="validation-pattern-description"
        v-slot="{ describedBy }"
        :label="t(`panel.validations.patternDescription${inForm ? 'Form' : ''}`)"
        :hint="t(`panel.validations.patternDescriptionHint${inForm ? 'Form' : ''}`)"
        :error="fieldError('validations.pattern.description')"
      >
        <input
          id="validation-pattern-description"
          :value="pattern.description"
          :aria-describedby="describedBy"
          autocomplete="off"
          @input="setPattern({ description: ($event.target as HTMLInputElement).value })"
        />
      </FormField>
    </template>

    <FormField
      v-if="type === 'media' || type === 'gallery'"
      id="field-extensions"
      v-slot="{ describedBy }"
      :label="t('panel.validations.extensions')"
      :hint="t('panel.validations.extensionsHint')"
      :error="fieldError('settings.extensions')"
    >
      <input
        id="field-extensions"
        :value="fieldExtensions({ settings }).join(', ')"
        :aria-describedby="describedBy"
        spellcheck="false"
        autocapitalize="off"
        autocomplete="off"
        @change="setExtensions"
      />
    </FormField>

    <fieldset v-if="supports('values')" class="field-validations__values">
      <legend class="field-validations__legend">{{ t('panel.validations.values') }}</legend>
      <ul v-if="validations.values?.length" class="field-validations__tags">
        <li v-for="value in validations.values" :key="value" class="field-validations__tag">
          {{ value }}
          <button
            type="button"
            class="field-validations__remove"
            :aria-label="t('panel.validations.removeValue', { value })"
            @click="removeValue(value)"
          >
            <AppIcon :icon="X" :size="12" />
          </button>
        </li>
      </ul>
      <div class="field-validations__add">
        <input
          v-model="newValue"
          :aria-label="t('panel.validations.newValue')"
          :placeholder="t('panel.validations.newValue')"
          autocomplete="off"
          @keydown.enter.prevent="addValue"
        />
        <AppButton variant="secondary" @click="addValue">
          {{ t('panel.validations.addValue') }}
        </AppButton>
      </div>
      <p v-if="fieldError('validations.values')" class="field-validations__error" role="alert">
        {{ fieldError('validations.values') }}
      </p>
      <p v-else class="field-validations__hint">{{ t('panel.validations.valuesHint') }}</p>
    </fieldset>
  </div>
</template>

<style lang="scss" scoped>
.field-validations {
  display: grid;
  gap: var(--space-m);

  &__switch-field {
    display: grid;
    gap: var(--space-2xs);
  }

  &__switch {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-m);
  }

  &__values {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__tag {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    padding: 0.125rem 0.25rem 0.125rem var(--space-xs);
    font-size: var(--text-s);
    background: var(--color-neutral-soft);
    border-radius: var(--radius-s);
  }

  &__remove {
    display: grid;
    place-items: center;
    width: 1.125rem;
    height: 1.125rem;
    padding: 0;
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &__add {
    display: flex;
    gap: var(--space-xs);

    input {
      flex: 1;
      min-width: 0;
      height: var(--control-height);
      padding: 0 var(--space-s);
      font: inherit;
      color: inherit;
      background: var(--color-input);
      border: 1px solid var(--color-border-strong);
      border-radius: var(--radius);
    }
  }

  &__hint,
  &__error {
    margin: 0;
    font-size: var(--text-hint);
  }

  &__hint {
    color: var(--color-faint);
  }

  &__error {
    color: var(--color-danger);
  }
}
</style>
