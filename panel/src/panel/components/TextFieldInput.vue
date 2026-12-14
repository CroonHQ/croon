<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import TextInput from './TextInput.vue'

/** The editor of a text, a web address, or an email address: one line, as the field's settings say. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const type = computed(() => {
  if (props.field.type === 'url') return 'url'
  if (props.field.type === 'email') return 'email'

  return 'text'
})
const text = computed({
  get: () => (typeof model.value === 'string' ? model.value : null),
  set: (value: string | null) => {
    model.value = value
  },
})
</script>

<template>
  <TextInput
    :id="id"
    v-model="text"
    :type="type"
    :placeholder="field.presentation.placeholder"
    :maxlength="field.validations.length?.max"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
