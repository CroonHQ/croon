<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { NavBadge } from '../navBadges'

/**
 * The pill at the end of a sidebar item that says something waits on its
 * screen: what it shows for the eye, and what it means for assistive
 * technology (`panel.nav.badges.*`).
 */
const props = defineProps<{
  badge: NavBadge
}>()

const { t } = useI18n()

function label(): string {
  const values = props.badge.label.values ?? {}

  return t(
    `panel.nav.badges.${props.badge.label.key}`,
    values,
    typeof values.n === 'number' ? values.n : 1,
  )
}
</script>

<template>
  <span class="nav-pill" :class="`nav-pill--${badge.tone}`">
    <span aria-hidden="true">{{ badge.text }}</span>
    <span class="visually-hidden">{{ label() }}</span>
  </span>
</template>

<style lang="scss" scoped>
// Pushed to the end of the item, like a count beside a mailbox.
.nav-pill {
  flex: none;
  min-width: 1.25rem;
  padding: 0.0625rem 0.375rem;
  margin-left: auto;
  font-size: var(--text-2xs);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  line-height: 1.4;
  text-align: center;
  border-radius: 999px;

  &--accent {
    color: var(--color-accent-text);
    background: var(--color-accent-soft);
  }

  &--danger {
    color: var(--color-danger);
    background: var(--color-danger-soft);
  }
}
</style>
