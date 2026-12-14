<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import NumberInput from './NumberInput.vue'

/** The editor of a number: whole or not, as the field's integer setting says, within its range. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const range = computed(() => props.field.validations.range)
const number = computed({
  get: () => (typeof model.value === 'number' ? model.value : null),
  set: (value: number | null) => {
    model.value = value
  },
})
</script>

<template>
  <NumberInput
    :id="id"
    v-model="number"
    :placeholder="field.presentation.placeholder"
    :step="field.settings.integer === true ? 1 : 'any'"
    :min="range?.min"
    :max="range?.max"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
