<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import DateTimeInput from './DateTimeInput.vue'

/** The editor of a date or a moment, as the field's `includeTime` setting says. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const date = computed({
  get: () => (typeof model.value === 'string' ? model.value : null),
  set: (value: string | null) => {
    model.value = value
  },
})
</script>

<template>
  <DateTimeInput
    :id="id"
    v-model="date"
    :include-time="field.settings.includeTime !== false"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
