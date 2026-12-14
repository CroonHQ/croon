<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import type { SelectOption } from '../schema/types'

/** The editor of a choice that a field presents as buttons; "None" comes first unless a value is required. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
const { t } = useI18n()

const options = computed(() =>
  Array.isArray(props.field.settings.options)
    ? (props.field.settings.options as SelectOption[])
    : [],
)
const segments = computed(() => [
  ...(props.field.required ? [] : [{ value: '', label: t('panel.records.none') }]),
  ...options.value,
])
const segmentValue = computed({
  get: () => (typeof model.value === 'string' ? model.value : props.field.required ? null : ''),
  set: (value: string | null) => {
    model.value = value === '' ? null : value
  },
})
</script>

<template>
  <SegmentedControl
    :id="id"
    v-model="segmentValue"
    :name="id"
    :options="segments"
    :labelledby="`${id}-label`"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
