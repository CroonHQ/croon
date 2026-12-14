<script setup lang="ts">
/**
 * One line of text in a native input, drawn like the panel's other
 * controls. Emptying it gives null, so an empty value is never stored as
 * an empty string. Attributes it does not declare (such as `autocomplete`
 * or `aria-label`) reach the input.
 */
defineProps<{
  id?: string
  describedBy?: string
  invalid?: boolean
  placeholder?: string
  maxlength?: number
  /** What the browser checks and which keyboard it offers; `text` when left out. */
  type?: 'text' | 'url' | 'email'
}>()

const model = defineModel<string | null>({ required: true })

function setText(event: Event): void {
  const value = (event.target as HTMLInputElement).value
  model.value = value === '' ? null : value
}
</script>

<template>
  <input
    :id="id"
    class="text-input"
    :type="type ?? 'text'"
    :value="model ?? ''"
    :placeholder="placeholder || undefined"
    :maxlength="maxlength"
    :aria-describedby="describedBy"
    :aria-invalid="invalid"
    @input="setText"
  />
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.text-input {
  @include text-control;
}
</style>
