<script setup lang="ts">
import type { Component } from 'vue'
import AppIcon from './AppIcon.vue'

/**
 * A short message about the screen as a whole, such as a locked structure or
 * a conversion in progress, with an optional icon, actions, and details
 * below the text (a list of errors, for example). The `success` tone stays
 * green whatever the project's accent colour. It is a note for assistive
 * technology, not a live region: it describes a state, and the change that
 * caused it is announced where it happened.
 */
withDefaults(
  defineProps<{
    tone?: 'neutral' | 'accent' | 'success' | 'warning' | 'danger'
    icon?: Component
  }>(),
  { tone: 'neutral', icon: undefined },
)
</script>

<template>
  <div class="app-notice" :class="`app-notice--${tone}`" role="note">
    <div class="app-notice__layout">
      <AppIcon v-if="icon" class="app-notice__icon" :icon="icon" :size="15" />
      <div class="app-notice__body">
        <p class="app-notice__text"><slot /></p>
        <div v-if="$slots.details" class="app-notice__details"><slot name="details" /></div>
      </div>
      <span v-if="$slots.actions" class="app-notice__actions"><slot name="actions" /></span>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.app-notice {
  // The notice's own width decides the layout, not the screen's: a notice
  // in a narrow column puts its actions below the text on a wide screen too.
  container-type: inline-size;
  padding: var(--space-s) var(--space-m);
  font-size: var(--text-s);
  border-radius: var(--radius-l);

  &--neutral {
    color: var(--color-muted);
    background: var(--color-surface);
    border: 1px solid var(--color-border);
  }

  &--accent {
    background: var(--color-accent-soft);

    .app-notice__icon {
      color: var(--color-accent);
    }
  }

  &--success {
    background: var(--color-success-soft);

    .app-notice__icon {
      color: var(--color-success);
    }
  }

  &--warning {
    color: var(--color-warning);
    background: var(--color-warning-soft);
  }

  &--danger {
    color: var(--color-danger);
    background: var(--color-danger-soft);
  }

  // Links take the notice's colour, as its text does, underlined.
  :deep(a) {
    color: inherit;
    text-decoration: underline;
    text-underline-offset: 0.15em;
  }

  &__layout {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__layout:has(&__details) {
    align-items: flex-start;
  }

  &__body {
    flex: 1;
    min-width: 0;
  }

  &__text {
    margin: 0;
  }

  &__details {
    margin-top: var(--space-xs);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);

    // Buttons reach into the padding so the notice keeps its height; a text
    // link keeps the same margin on the right as the text on the left.
    &:has(button) {
      margin: calc(var(--space-2xs) * -1) calc(var(--space-xs) * -1) calc(var(--space-2xs) * -1) 0;
    }
  }

  // In a narrow notice the actions take their own line below the text,
  // starting where it does.
  @container (width < 30rem) {
    &__layout {
      flex-wrap: wrap;
      row-gap: var(--space-xs);
    }

    &__actions {
      flex-basis: 100%;

      &:has(button) {
        margin-top: 0;
      }
    }

    &__icon ~ &__actions {
      padding-left: calc(0.9375rem + var(--space-s));
    }
  }
}
</style>
