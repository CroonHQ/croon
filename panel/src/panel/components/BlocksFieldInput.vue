<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import BlocksInput from './BlocksInput.vue'

/** The editor of modular content: cards of blocks, keyed by the field's error path. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
const emit = defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <BlocksInput
    :id="id"
    v-model="model"
    :field="field"
    :path="path ?? field.apiKey"
    :described-by="describedBy"
    :readonly="readonly"
    @unreadable="emit('unreadable', $event)"
  />
</template>
