<script setup lang="ts">
import type { Field } from '../schema/types'

/**
 * Several fields chosen from a few, as buttons that turn on and off. With
 * `allLabel`, a first button stands for every field: it is on while none is
 * chosen, and pressing it clears the choice.
 */
defineProps<{
  fields: readonly Field[]
  /** Names the group for screen readers. */
  label: string
  allLabel?: string
}>()

const chosen = defineModel<string[]>({ required: true })

function toggle(apiKey: string): void {
  chosen.value = chosen.value.includes(apiKey)
    ? chosen.value.filter((item) => item !== apiKey)
    : [...chosen.value, apiKey]
}
</script>

<template>
  <div class="field-choice" role="group" :aria-label="label">
    <button
      v-if="allLabel"
      class="field-choice__option"
      type="button"
      :aria-pressed="chosen.length === 0"
      @click="chosen = []"
    >
      {{ allLabel }}
    </button>
    <button
      v-for="field in fields"
      :key="field.id"
      class="field-choice__option"
      type="button"
      :aria-pressed="chosen.includes(field.apiKey)"
      @click="toggle(field.apiKey)"
    >
      {{ field.label }}
    </button>
  </div>
</template>

<style lang="scss" scoped>
.field-choice {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2xs);

  &__option {
    max-width: 100%;
    min-height: var(--control-height-compact);
    padding: 0.125rem 0.625rem;
    font: inherit;
    font-size: var(--text-s);
    color: var(--color-muted);
    overflow-wrap: anywhere;
    background: var(--color-input);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-m);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &[aria-pressed='true'] {
      color: var(--color-accent);
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }
}
</style>
