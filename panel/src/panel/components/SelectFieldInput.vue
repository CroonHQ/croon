<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import type { SelectOption } from '../schema/types'
import SelectInput from './SelectInput.vue'

/** The editor of a choice: the field's options in a dropdown with "None" first. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const options = computed(() =>
  Array.isArray(props.field.settings.options)
    ? (props.field.settings.options as SelectOption[])
    : [],
)
const choice = computed({
  get: () => (typeof model.value === 'string' ? model.value : null),
  set: (value: string | null) => {
    model.value = value
  },
})
</script>

<template>
  <SelectInput
    :id="id"
    v-model="choice"
    :options="options"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
