<script setup lang="ts">
/**
 * A number in a native input, drawn like the panel's other controls.
 * Emptying it gives null; anything else is stored as a number.
 */
defineProps<{
  id?: string
  describedBy?: string
  invalid?: boolean
  placeholder?: string
  min?: number
  max?: number
  /** The interval the arrows move by and the value must keep: 1 for whole numbers, any when left out. */
  step?: number | 'any'
}>()

const model = defineModel<number | null>({ required: true })

function setNumber(event: Event): void {
  const value = (event.target as HTMLInputElement).value
  model.value = value === '' ? null : Number(value)
}
</script>

<template>
  <input
    :id="id"
    class="number-input"
    type="number"
    :value="model ?? ''"
    :placeholder="placeholder || undefined"
    :step="step ?? 'any'"
    :min="min"
    :max="max"
    :aria-describedby="describedBy"
    :aria-invalid="invalid"
    @input="setNumber"
  />
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.number-input {
  @include text-control;
}
</style>
