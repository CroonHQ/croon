<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'

/** The editor of a yes or no that a field presents as a checkbox. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <input
    :id="id"
    class="field-input__checkbox"
    type="checkbox"
    :checked="model === true"
    :aria-describedby="describedBy"
    @change="model = ($event.target as HTMLInputElement).checked"
  />
</template>

<style lang="scss" scoped>
.field-input {
  &__checkbox {
    margin: 0.625rem 0;
  }
}
</style>
