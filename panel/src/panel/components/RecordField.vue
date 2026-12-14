<script setup lang="ts">
import { computed, inject } from 'vue'
import { useI18n } from 'vue-i18n'
import AppNotice from '../../shared/components/AppNotice.vue'
import FormField from '../../shared/components/FormField.vue'
import { recordContextKey } from '../content/recordContext'
import type { SlugSource } from '../editors/slugify'
import type { Field } from '../schema/types'
import { isFieldLocked, registries, type FieldActionProps } from '../registries'
import { useSchema } from '../schema/useSchema'
import FieldInput from './FieldInput.vue'
import { needsValue } from '../schema/fieldTypes'

/**
 * One field of the record editor: its label, the control for its value in
 * the language shown, and its help text or error. Its control's ID is
 * `idPrefix` and the field's API name. A `readonly` field shows its value
 * in disabled controls, for values the person's role may read but not
 * change, as does a field a registered field lock makes read only; the
 * server refuses changes to them anyway. `path` is the error
 * key of the value, which the fields inside its blocks extend. A field
 * whose type is missing shows only a notice: it is locked, and its value
 * stays as it is. A field the person may change ends its label's row
 * with the actions packages add (`registries.fieldActions`), given the
 * record of the form around it (`recordContextKey`).
 */
const props = withDefaults(
  defineProps<{
    field: Field
    idPrefix?: string
    /** The language being edited, shown after the label of translated fields. */
    locale?: string
    /** The API name, shown to people who can change the schema. */
    code?: string
    error?: string
    /** For a slug made from another field: that field and its value. */
    source?: SlugSource
    readonly?: boolean
    /** The value's error key, such as `sections` or `sections.ca`; the API name by default. */
    path?: string
  }>(),
  {
    idPrefix: 'value',
    path: undefined,
    locale: undefined,
    code: undefined,
    error: undefined,
    source: undefined,
    readonly: false,
  },
)

const value = defineModel<unknown>({ required: true })

/** A value the editor cannot send yet, or null once it can: see `FieldInput`. */
const emit = defineEmits<{ unreadable: [code: string | null] }>()

const { t } = useI18n()
const schema = useSchema()
const locked = computed(() => schema.isLocked(props.field))
const fixed = computed(() => props.readonly || isFieldLocked(props.field))
const record = inject(recordContextKey, null)
/** Packages register their actions as the panel starts, so a form without any never builds their props. */
const actions = registries.fieldActions.all()
/** What the actions beside the field are given; null where it has none. */
const actionProps = computed<FieldActionProps | null>(() =>
  actions.length > 0 && record && !locked.value && !fixed.value
    ? {
        model: record.model(),
        field: props.field,
        recordId: record.recordId(),
        locale: record.locale(),
        locales: record.locales(),
        values: record.values(),
        value: value.value,
        setValue: (next) => {
          value.value = next
        },
      }
    : null,
)
</script>

<template>
  <FormField
    :id="`${idPrefix}-${field.apiKey}`"
    :label="field.label"
    :required="needsValue(field) && !locked"
    :group="locked"
    :detail="locale"
    :code="code"
    :hint="field.presentation.help || undefined"
    :error="error"
  >
    <template v-if="actions.length > 0 && actionProps" #actions>
      <component
        :is="action.component"
        v-for="action in actions"
        :key="action.name"
        v-bind="actionProps"
      />
    </template>
    <template #default="{ describedBy }">
      <AppNotice v-if="locked" tone="warning">
        {{ t('panel.fields.typeMissingNotice', { type: field.type }) }}
      </AppNotice>
      <fieldset v-else class="record-field__controls" :disabled="fixed">
        <FieldInput
          :id="`${idPrefix}-${field.apiKey}`"
          v-model="value"
          :field="field"
          :described-by="describedBy"
          :invalid="Boolean(error)"
          :source="source"
          :readonly="fixed"
          :path="path ?? field.apiKey"
          @unreadable="emit('unreadable', $event)"
        />
      </fieldset>
    </template>
  </FormField>
</template>

<style lang="scss" scoped>
// A fieldset only to disable every control of a read-only value at once;
// it adds nothing to the layout. Its values read as fixed, not as missing.
// Rich text editors, the core's and packages', are their `textbox`.
.record-field__controls {
  display: contents;

  &:disabled :deep(:is(input:not([type='checkbox']), textarea, select, [role='textbox'])) {
    color: var(--color-muted);
    background: var(--color-surface);
    cursor: not-allowed;
  }
}
</style>
