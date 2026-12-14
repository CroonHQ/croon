<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { FIELD_WIDTHS, PLACEHOLDER_EDITORS, fieldType } from '../schema/fieldTypes'
import type { FieldTypeName, FieldWidth, Presentation } from '../schema/types'

/**
 * The Presentation tab of the field dialog: help text, placeholder, a
 * slug's prefix, editor, width, and whether records are named after the
 * field. None of it changes stored values. A form's is for the site that
 * draws it, which reads it from the form's definition, and its hints say
 * so.
 */
const props = defineProps<{
  type: FieldTypeName
  /** The field's settings, which may decide its editors. */
  settings: Record<string, unknown>
  fieldError: (key: string) => string | undefined
  /** Whether the field belongs to a form. */
  inForm?: boolean
}>()

const presentation = defineModel<Presentation>({ required: true })
const title = defineModel<boolean>('title', { required: true })
const { t } = useI18n()

const entry = computed(() => fieldType(props.type))
const editors = computed(() => entry.value.editors(props.settings))
const editorOptions = computed(() =>
  editors.value.map((editor) => ({
    value: editor,
    label: t(`panel.presentation.editors.${editor}`),
  })),
)
const widthOptions = FIELD_WIDTHS.map((width) => ({
  value: String(width),
  label: t('panel.presentation.widthOption', { width }),
}))
const width = computed({
  get: () => String(presentation.value.width),
  set: (value: string | null) => {
    presentation.value = { ...presentation.value, width: Number(value ?? 100) as FieldWidth }
  },
})
const editor = computed({
  get: () => presentation.value.editor,
  set: (value: string | null) => {
    presentation.value = { ...presentation.value, editor: value ?? editors.value[0] }
  },
})

/** The text of `key`: a form's own, which speaks of the site, or the panel's. */
function formText(key: string): string {
  return t(`panel.presentation.${key}${props.inForm ? 'Form' : ''}`)
}

function setText(key: 'help' | 'placeholder' | 'prefix', event: Event): void {
  presentation.value = { ...presentation.value, [key]: (event.target as HTMLInputElement).value }
}
</script>

<template>
  <div class="field-presentation">
    <FormField
      id="field-help"
      v-slot="{ describedBy }"
      :label="t('panel.presentation.help')"
      :hint="formText('helpHint')"
      :error="fieldError('presentation.help')"
    >
      <input
        id="field-help"
        :value="presentation.help"
        :aria-describedby="describedBy"
        autocomplete="off"
        @input="setText('help', $event)"
      />
    </FormField>
    <FormField
      v-if="PLACEHOLDER_EDITORS.includes(presentation.editor)"
      id="field-placeholder"
      v-slot="{ describedBy }"
      :label="t('panel.presentation.placeholder')"
      :hint="formText('placeholderHint')"
      :error="fieldError('presentation.placeholder')"
    >
      <input
        id="field-placeholder"
        :value="presentation.placeholder"
        :aria-describedby="describedBy"
        autocomplete="off"
        @input="setText('placeholder', $event)"
      />
    </FormField>
    <FormField
      v-if="type === 'slug'"
      id="field-prefix"
      v-slot="{ describedBy }"
      :label="t('panel.presentation.prefix')"
      :hint="t('panel.presentation.prefixHint')"
      :error="fieldError('presentation.prefix')"
    >
      <input
        id="field-prefix"
        :value="presentation.prefix ?? ''"
        :aria-describedby="describedBy"
        maxlength="60"
        autocomplete="off"
        spellcheck="false"
        @input="setText('prefix', $event)"
      />
    </FormField>
    <FormField
      v-if="editorOptions.length > 1"
      id="field-editor"
      :label="formText('editor')"
      :error="fieldError('presentation.editor')"
    >
      <SegmentedControl
        id="field-editor"
        v-model="editor"
        name="field-editor"
        labelledby="field-editor-label"
        :options="editorOptions"
      />
    </FormField>
    <FormField
      id="field-width"
      :label="t('panel.presentation.width')"
      :hint="formText('widthHint')"
      :error="fieldError('presentation.width')"
    >
      <SegmentedControl
        id="field-width"
        v-model="width"
        name="field-width"
        labelledby="field-width-label"
        described-by="field-width-hint"
        :options="widthOptions"
      />
    </FormField>
    <div v-if="entry.canBeTitle" class="field-presentation__title">
      <label class="field-presentation__switch">
        <AppSwitch v-model="title" aria-describedby="field-title-hint" />
        {{ t('panel.presentation.title') }}
      </label>
      <p
        v-if="fieldError('titleField')"
        id="field-title-hint"
        class="field-presentation__error"
        role="alert"
      >
        {{ fieldError('titleField') }}
      </p>
      <p v-else id="field-title-hint" class="field-presentation__hint">
        {{ formText('titleHint') }}
      </p>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.field-presentation {
  display: grid;
  gap: var(--space-m);

  &__title {
    display: grid;
    gap: var(--space-2xs);
  }

  &__switch {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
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
