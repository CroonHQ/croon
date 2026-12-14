<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import type { SelectOption } from '../schema/types'

/** The editor of several choices: a checkbox for each option. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const options = computed(() =>
  Array.isArray(props.field.settings.options)
    ? (props.field.settings.options as SelectOption[])
    : [],
)
const listValue = computed(() => (Array.isArray(model.value) ? (model.value as string[]) : []))

function toggleOption(value: string, checked: boolean): void {
  model.value = checked
    ? [...listValue.value, value]
    : listValue.value.filter((item) => item !== value)
}
</script>

<template>
  <fieldset :id="id" class="field-input__options" :aria-describedby="describedBy">
    <legend class="visually-hidden">{{ field.label }}</legend>
    <label v-for="option in options" :key="option.value" class="field-input__option">
      <input
        type="checkbox"
        :checked="listValue.includes(option.value)"
        @change="toggleOption(option.value, ($event.target as HTMLInputElement).checked)"
      />
      {{ option.label }}
    </label>
  </fieldset>
</template>

<style lang="scss" scoped>
.field-input {
  &__options {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs) var(--space-m);
    margin: 0;
    padding: var(--space-xs) 0;
    border: 0;
  }

  &__option {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }
}
</style>
