<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import SlugInput from './SlugInput.vue'

/** The editor of a slug: its prefix, placeholder, and length come from the field. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <SlugInput
    :id="id"
    v-model="model"
    :source="source"
    :prefix="field.presentation.prefix || undefined"
    :placeholder="field.presentation.placeholder || undefined"
    :described-by="describedBy"
    :invalid="invalid"
    :maxlength="field.validations.length?.max"
  />
</template>
