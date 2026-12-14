<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'

/** The editor of a plain long text: a native textarea. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const placeholder = computed(() => props.field.presentation.placeholder || undefined)

function setText(event: Event): void {
  const value = (event.target as HTMLTextAreaElement).value
  model.value = value === '' ? null : value
}
</script>

<template>
  <textarea
    :id="id"
    :value="typeof model === 'string' ? model : ''"
    :placeholder="placeholder"
    :aria-describedby="describedBy"
    :aria-invalid="invalid"
    :maxlength="field.validations.length?.max"
    rows="5"
    @input="setText"
  />
</template>
