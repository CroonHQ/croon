<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import JsonInput from './JsonInput.vue'

/** The editor of a JSON value; it reports text that is not valid JSON as unreadable. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
const emit = defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <JsonInput
    :id="id"
    v-model="model"
    :placeholder="field.presentation.placeholder || undefined"
    :described-by="describedBy"
    :invalid="invalid"
    @unreadable="emit('unreadable', $event)"
  />
</template>
