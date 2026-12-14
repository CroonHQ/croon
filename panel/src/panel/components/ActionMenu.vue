<script lang="ts">
import type { Component } from 'vue'

export interface ActionMenuItem<K extends string> {
  key: K
  label: string
  icon: Component
  /** Red, for what removes or stops something; set apart by a line. */
  danger?: boolean
}
</script>

<script setup lang="ts" generic="T extends string">
import { Ellipsis } from '@lucide/vue'
import {
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuPortal,
  DropdownMenuRoot,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from 'reka-ui'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'

/**
 * A "⋯" menu: of a row in a table (a person, a role), of a page header,
 * or of a selection bar. One button that names what it acts on
 * (`label`), and the actions it offers.
 * A `trigger` slot replaces the "⋯" button by its own button, such as
 * "Add block". Reka UI handles the menu roles, arrow keys, typeahead, and
 * focus return.
 */
defineProps<{
  label: string
  items: ActionMenuItem<T>[]
  disabled?: boolean
}>()

const emit = defineEmits<{ select: [key: T] }>()
</script>

<template>
  <DropdownMenuRoot :modal="false">
    <DropdownMenuTrigger v-if="$slots.trigger" as-child :disabled="disabled">
      <slot name="trigger" />
    </DropdownMenuTrigger>
    <AppTooltip v-else :text="label">
      <DropdownMenuTrigger class="action-menu__trigger" :disabled="disabled" :aria-label="label">
        <AppIcon :icon="Ellipsis" />
      </DropdownMenuTrigger>
    </AppTooltip>
    <DropdownMenuPortal>
      <DropdownMenuContent class="action-menu" align="end" :side-offset="4">
        <template v-for="(item, index) in items" :key="item.key">
          <DropdownMenuSeparator
            v-if="item.danger && index > 0 && !items[index - 1]?.danger"
            class="action-menu__separator"
          />
          <DropdownMenuItem
            class="action-menu__item"
            :class="{ 'action-menu__item--danger': item.danger }"
            @select="emit('select', item.key)"
          >
            <AppIcon :icon="item.icon" />
            {{ item.label }}
          </DropdownMenuItem>
        </template>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>

<!-- Not scoped: the menu renders in a portal at the end of <body>. -->
<style lang="scss">
.action-menu {
  z-index: 60;
  min-width: 13rem;
  padding: var(--space-2xs);
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);
  box-shadow: var(--shadow-overlay);

  &__trigger {
    display: grid;
    flex: none;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    padding: 0;
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover:not(:disabled),
    &[data-state='open'] {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:disabled {
      cursor: not-allowed;
      opacity: 0.55;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }
  }

  &__item {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 1.875rem;
    padding: 0 var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-text);
    border-radius: var(--radius-s);
    outline: none;
    cursor: pointer;
    user-select: none;

    .app-icon {
      color: var(--color-muted);
    }

    &[data-highlighted] {
      background: var(--color-hover);
    }

    &--danger,
    &--danger .app-icon {
      color: var(--color-danger);
    }
  }

  &__separator {
    height: 1px;
    margin: var(--space-2xs) calc(var(--space-2xs) * -1);
    background: var(--color-border);
  }
}
</style>
