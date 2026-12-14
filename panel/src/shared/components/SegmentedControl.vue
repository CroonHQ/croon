<script setup lang="ts" generic="T extends string">
import AppTooltip from './AppTooltip.vue'

/**
 * One choice among a few, shown side by side: a group of radio buttons drawn
 * as segments. Arrow keys move between them, as in any radio group. The
 * `option` slot replaces the text of each segment.
 */
defineProps<{
  name: string
  options: { value: T; label: string; title?: string }[]
  /** Id of the element that names the group, such as a field's label. */
  labelledby?: string
  label?: string
  describedBy?: string
  invalid?: boolean
}>()

defineSlots<{
  option?: (props: { option: { value: T; label: string; title?: string } }) => unknown
}>()

const model = defineModel<T | null>({ required: true })
</script>

<template>
  <div
    class="segmented-control"
    role="radiogroup"
    :aria-labelledby="labelledby"
    :aria-label="label"
    :aria-describedby="describedBy"
  >
    <template v-for="option in options" :key="option.value">
      <AppTooltip v-if="option.title" v-slot="{ id }" :text="option.title">
        <label class="segmented-control__option">
          <input
            v-model="model"
            class="segmented-control__input"
            type="radio"
            :name="name"
            :value="option.value"
            :aria-describedby="id"
            :aria-invalid="invalid || undefined"
          />
          <slot name="option" :option="option">{{ option.label }}</slot>
        </label>
      </AppTooltip>
      <label v-else class="segmented-control__option">
        <input
          v-model="model"
          class="segmented-control__input"
          type="radio"
          :name="name"
          :value="option.value"
          :aria-invalid="invalid || undefined"
        />
        <slot name="option" :option="option">{{ option.label }}</slot>
      </label>
    </template>
  </div>
</template>

<style lang="scss" scoped>
.segmented-control {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 2px;
  width: fit-content;
  max-width: 100%;
  padding: 2px;
  background: var(--color-input);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);

  &__option {
    position: relative;
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    // The group is one control tall: its border and padding take the rest.
    min-height: calc(var(--control-height) - 6px);
    padding: 0 0.625rem;
    font-size: var(--text-s);
    color: var(--color-muted);
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    // The accent tinted into the surface, with accent text that keeps 4.5:1
    // on that tint (`--color-accent-text`, pulled towards the text colour
    // for a light project accent) in both themes.
    &:has(:checked) {
      color: var(--color-accent-text);
      background: color-mix(in srgb, var(--color-accent) 12%, var(--color-input));
      box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--color-accent) 55%, transparent);
    }

    // A ring outside the segment, apart from the selected one's border.
    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__input {
    position: absolute;
    inset: 0;
    margin: 0;
    opacity: 0;
    cursor: pointer;
  }
}
</style>
