<script setup lang="ts">
import { Check } from '@lucide/vue'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * One choice among several, one under another, for a list already in a
 * dropdown, where a select would be a second one to open. Radio buttons
 * underneath, so the arrow keys move between them.
 */
defineProps<{
  name: string
  /** Names the group for screen readers. */
  label: string
  options: readonly { value: string; label: string }[]
}>()

const chosen = defineModel<string>({ required: true })
</script>

<template>
  <div class="option-list" role="radiogroup" :aria-label="label">
    <label v-for="option in options" :key="option.value" class="option-list__option">
      <input
        v-model="chosen"
        class="option-list__input"
        type="radio"
        :name="name"
        :value="option.value"
      />
      <span class="option-list__label">{{ option.label }}</span>
      <AppIcon v-if="chosen === option.value" :icon="Check" :size="14" />
    </label>
  </div>
</template>

<style lang="scss" scoped>
.option-list {
  display: grid;
  min-width: 0;

  &__option {
    position: relative;
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-height: var(--control-height);
    padding: 0 var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-muted);
    border-radius: var(--radius-s);

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:has(:checked) {
      color: var(--color-accent-text);
    }

    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: -2px;
    }
  }

  &__input {
    position: absolute;
    inset: 0;
    margin: 0;
    opacity: 0;
    cursor: pointer;
  }

  &__label {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
  }
}
</style>
