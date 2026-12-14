<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import LocationInput from './LocationInput.vue'

/** The editor of a location; it reports half a location as unreadable. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
const emit = defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <LocationInput
    :id="id"
    v-model="model"
    :described-by="describedBy"
    :invalid="invalid"
    @unreadable="emit('unreadable', $event)"
  />
</template>
