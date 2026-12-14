<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/**
 * A choice in a native dropdown, drawn like the panel's other controls,
 * with "None" first (choosing it gives null) unless a value is required.
 */
defineProps<{
  id?: string
  describedBy?: string
  invalid?: boolean
  options: readonly { value: string; label: string }[]
  /** Leaves out "None", for a choice that must have a value. */
  required?: boolean
}>()

const model = defineModel<string | null>({ required: true })
const { t } = useI18n()
</script>

<template>
  <select
    :id="id"
    class="select-input"
    :value="model ?? ''"
    :aria-describedby="describedBy"
    :aria-invalid="invalid"
    @change="model = ($event.target as HTMLSelectElement).value || null"
  >
    <option v-if="!required" value="">{{ t('panel.common.none') }}</option>
    <option v-for="option in options" :key="option.value" :value="option.value">
      {{ option.label }}
    </option>
  </select>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.select-input {
  @include text-control;
  @include select-chevron;
}
</style>
