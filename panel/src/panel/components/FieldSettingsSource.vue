<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FormField from '../../shared/components/FormField.vue'
import { withOptional, type FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * The text field a slug field is made from, as a part of the field
 * dialog's settings.
 */
const props = defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

/** A slug is made from a single line of text of the same model. */
const sources = computed(() => props.fields.filter((field) => field.type === 'text'))
const source = computed({
  get: () => (typeof settings.value.source === 'string' ? settings.value.source : ''),
  set: (value: string) => {
    settings.value = withOptional(settings.value, 'source', value)
  },
})
</script>

<template>
  <FormField
    id="field-source"
    v-slot="{ describedBy }"
    :label="t('panel.settings.source')"
    :hint="t('panel.settings.sourceHint')"
    :error="fieldError('settings.source')"
  >
    <select id="field-source" v-model="source" :aria-describedby="describedBy">
      <option value="">{{ t('panel.settings.noSource') }}</option>
      <option v-for="field in sources" :key="field.id" :value="field.id">
        {{ field.label }}
      </option>
    </select>
  </FormField>
</template>
