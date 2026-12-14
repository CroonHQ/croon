<script setup lang="ts">
import { useTemplateRef } from 'vue'

/**
 * The top of a tab on a screen that gathers several (Integrations, Team):
 * a line about what the tab holds and its main actions, which the screen's
 * header would hold on a screen of its own. Focus can move to it, for
 * example after the item in focus was removed.
 */
defineProps<{ description: string }>()

defineSlots<{ actions?: () => unknown }>()

const text = useTemplateRef('text')

function focus(): void {
  text.value?.focus()
}

defineExpose({ focus })
</script>

<template>
  <div class="tab-intro">
    <p ref="text" class="tab-intro__text" tabindex="-1">{{ description }}</p>
    <div v-if="$slots.actions" class="tab-intro__actions">
      <slot name="actions" />
    </div>
  </div>
</template>

<style lang="scss" scoped>
.tab-intro {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-s);
  align-items: center;

  // A comfortable line length, however wide the page is.
  &__text {
    flex: 1 1 16rem;
    max-width: 65ch;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);

    &:focus {
      outline: none;
    }
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    margin-left: auto;
  }
}
</style>
